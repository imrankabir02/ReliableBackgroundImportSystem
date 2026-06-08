<?php

namespace App\Jobs;

use App\Models\ImportJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;

class DispatchImportBatchesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Create a new job instance.
     */
    public function __construct(
        protected ImportJob $importJob,
        protected string $vaultId
    ) {}

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $importJob = $this->importJob;

        // Mark import job as processing
        $importJob->update([
            'status' => ImportJob::STATUS_PROCESSING,
            'started_at' => now(),
        ]);

        $disk = Storage::disk($importJob->storage_disk);

        if (!$disk->exists($importJob->file_path)) {
            $importJob->update([
                'status' => ImportJob::STATUS_FAILED,
                'completed_at' => now(),
            ]);
            return;
        }

        $absolutePath = $disk->path($importJob->file_path);
        $filenameLower = strtolower($importJob->filename);

        $rows = [];
        $startRow = 1;

        if (str_ends_with($filenameLower, '.vcf') || str_ends_with($filenameLower, '.vcard')) {
            // Parse as vCard
            $content = file_get_contents($absolutePath);
            $cards = preg_split('/(?=BEGIN:VCARD)/i', $content);
            foreach ($cards as $card) {
                $card = trim($card);
                if (empty($card)) {
                    continue;
                }
                if (stripos($card, 'BEGIN:VCARD') !== false) {
                    $rows[] = ['vcard' => $card];
                }
            }
            $startRow = 1;
        } else {
            // Parse as CSV
            if (($handle = fopen($absolutePath, 'r')) !== false) {
                $headers = fgetcsv($handle);
                if ($headers) {
                    $headers = array_map(function ($h) {
                        return trim($h, " \t\n\r\0\x0B\u{FEFF}"); // Trim whitespace and BOM
                    }, $headers);

                    while (($data = fgetcsv($handle)) !== false) {
                        $row = [];
                        foreach ($headers as $index => $header) {
                            $row[$header] = $data[$index] ?? null;
                        }
                        $rows[] = $row;
                    }
                }
                fclose($handle);
            }
            $startRow = 2; // Data rows start at 2 (row 1 is header)
        }

        $totalRows = count($rows);

        if ($totalRows === 0) {
            $importJob->update([
                'total_rows' => 0,
                'status' => ImportJob::STATUS_COMPLETED,
                'completed_at' => now(),
            ]);

            // Cleanup the file
            if ($disk->exists($importJob->file_path)) {
                $disk->delete($importJob->file_path);
            }
            return;
        }

        // Update total rows count
        $importJob->update([
            'total_rows' => $totalRows,
        ]);

        $jobs = [];
        $chunks = array_chunk($rows, 50);

        foreach ($chunks as $chunk) {
            $jobs[] = new ImportBatchJob($importJob->id, $this->vaultId, $chunk, $startRow);
            $startRow += count($chunk);
        }

        // Dispatch chunk processing jobs using Bus batch
        Bus::batch($jobs)
            ->allowFailures()
            ->then(function ($batch) use ($importJob) {
                $importJob->refresh();
                if ($importJob->status !== ImportJob::STATUS_PROCESSING) {
                    return; // Already cancelled or failed via other mechanism
                }

                // §3.3: If ALL rows failed, status is 'failed'; otherwise 'completed'
                if ($importJob->processed_rows === 0 && $importJob->failed_rows > 0) {
                    $importJob->update([
                        'status' => ImportJob::STATUS_FAILED,
                        'completed_at' => now(),
                    ]);
                } else {
                    $importJob->update([
                        'status' => ImportJob::STATUS_COMPLETED,
                        'completed_at' => now(),
                    ]);
                }
            })
            ->catch(function ($batch, \Throwable $e) use ($importJob) {
                $importJob->refresh();
                if ($importJob->status === ImportJob::STATUS_PROCESSING) {
                    $importJob->update([
                        'status' => ImportJob::STATUS_FAILED,
                        'completed_at' => now(),
                    ]);
                }
            })
            ->finally(function ($batch) use ($importJob) {
                // Safely cleanup staged file — recreate disk to avoid serialization issues
                $cleanupDisk = Storage::disk($importJob->storage_disk);
                if ($cleanupDisk->exists($importJob->file_path)) {
                    $cleanupDisk->delete($importJob->file_path);
                }
            })
            ->dispatch();
    }
}
