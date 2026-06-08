<?php

namespace App\Jobs;

use App\Models\ImportError;
use App\Models\ImportJob;
use App\Domains\Contact\Dav\Services\ImportVCard;
use App\Domains\Contact\ManageContact\Services\CreateContact;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ImportBatchJob implements ShouldQueue
{
    use Batchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * The number of times the job may be attempted.
     */
    public int $tries = 3;

    /**
     * The maximum number of unhandled exceptions to allow before failing.
     */
    public int $maxExceptions = 1;

    /**
     * Create a new job instance.
     */
    public function __construct(
        protected int $importJobId,
        protected string $vaultId,
        protected array $chunk,
        protected int $startRowNumber
    ) {}

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $importJob = ImportJob::find($this->importJobId);

        if (!$importJob) {
            return;
        }

        // Check cancellation
        if ($this->isCancelled($importJob)) {
            return;
        }

        $successfulInChunk = 0;
        $failedInChunk = 0;
        $currentRowNumber = $this->startRowNumber;

        foreach ($this->chunk as $row) {
            // Check cancellation mid-batch
            if ($this->isCancelled($importJob)) {
                break;
            }

            try {
                DB::transaction(function () use ($importJob, $row) {
                    if (isset($row['vcard'])) {
                        // Import vCard
                        $importer = new ImportVCard();
                        $result = $importer->execute([
                            'account_id' => $importJob->account_id,
                            'author_id' => $importJob->user_id,
                            'vault_id' => $this->vaultId,
                            'entry' => $row['vcard'],
                            'behaviour' => ImportVCard::BEHAVIOUR_ADD,
                        ]);

                        if (isset($result['error'])) {
                            $reason = $result['reason'] ?? $result['error'];
                            throw new \Exception("vCard import failed: {$reason}");
                        }
                    } else {
                        // Import CSV
                        $firstName = $row['first_name'] ?? $row['firstname'] ?? null;
                        $lastName = $row['last_name'] ?? $row['lastname'] ?? null;

                        if (empty($firstName) && empty($lastName)) {
                            throw new \Exception('First name or last name is required.');
                        }

                        $creator = new CreateContact();
                        $creator->execute([
                            'account_id' => $importJob->account_id,
                            'author_id' => $importJob->user_id,
                            'vault_id' => $this->vaultId,
                            'first_name' => $firstName,
                            'last_name' => $lastName,
                            'middle_name' => $row['middle_name'] ?? $row['middlename'] ?? null,
                            'nickname' => $row['nickname'] ?? null,
                            'maiden_name' => $row['maiden_name'] ?? $row['maidenname'] ?? null,
                            'prefix' => $row['prefix'] ?? null,
                            'suffix' => $row['suffix'] ?? null,
                            'listed' => true,
                        ]);
                    }
                });

                $successfulInChunk++;
            } catch (\Throwable $e) {
                $failedInChunk++;

                // Record error details
                ImportError::create([
                    'import_job_id' => $this->importJobId,
                    'row_number' => $currentRowNumber,
                    'error_message' => $e->getMessage(),
                    'raw_data' => $row,
                ]);

                Log::warning("Import row {$currentRowNumber} failed: " . $e->getMessage());
            }

            $currentRowNumber++;
        }

        // Apply progress counter increments atomically
        if ($successfulInChunk > 0) {
            $importJob->increment('processed_rows', $successfulInChunk);
        }
        if ($failedInChunk > 0) {
            $importJob->increment('failed_rows', $failedInChunk);
        }
    }

    /**
     * Handle a job failure (job-level crash, not row-level error).
     * Cancels the entire batch so remaining batches don't execute.
     */
    public function failed(\Throwable $exception): void
    {
        Log::error("Import batch job failed (import_job_id={$this->importJobId}, start_row={$this->startRowNumber}): " . $exception->getMessage());

        // Cancel the Bus batch so no further batches run
        $this->batch()?->cancel();

        // Mark the import job as failed
        $importJob = ImportJob::find($this->importJobId);
        if ($importJob && $importJob->status === ImportJob::STATUS_PROCESSING) {
            $importJob->update([
                'status' => ImportJob::STATUS_FAILED,
                'completed_at' => now(),
            ]);

            ImportError::create([
                'import_job_id' => $this->importJobId,
                'row_number' => $this->startRowNumber,
                'error_message' => 'Batch processing crashed: ' . $exception->getMessage(),
                'raw_data' => [],
            ]);
        }
    }

    /**
     * Check if import job is cancelled.
     */
    protected function isCancelled(ImportJob $importJob): bool
    {
        if ($this->batch()?->cancelled()) {
            return true;
        }

        $cacheCancelled = Cache::get("import:cancelled:{$this->importJobId}");
        if ($cacheCancelled) {
            return true;
        }

        $importJob->refresh();
        return $importJob->status === ImportJob::STATUS_CANCELLED;
    }
}
