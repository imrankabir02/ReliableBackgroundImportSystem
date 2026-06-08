<?php

namespace App\Console\Commands;

use App\Models\ImportError;
use App\Models\ImportJob;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'import:recover-stuck')]
class RecoverStuckImports extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'import:recover-stuck';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Find import jobs stuck in processing or pending status for more than 30 minutes and mark them as failed.';

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
        $stuckTime = now()->subMinutes(30);

        $stuckJobs = ImportJob::whereIn('status', [ImportJob::STATUS_PENDING, ImportJob::STATUS_PROCESSING])
            ->where('updated_at', '<', $stuckTime)
            ->get();

        if ($stuckJobs->isEmpty()) {
            $this->info('No stuck import jobs found.');
            return;
        }

        foreach ($stuckJobs as $job) {
            $job->update([
                'status' => ImportJob::STATUS_FAILED,
                'completed_at' => now(),
            ]);

            // Add an audit log error record
            ImportError::create([
                'import_job_id' => $job->id,
                'row_number' => 0,
                'error_message' => 'Import job timed out or got stuck in queue and was automatically recovered.',
                'raw_data' => [],
            ]);

            $this->info("Recovered stuck import job ID: {$job->id} (Filename: {$job->filename})");
        }

        $this->info('Stuck import jobs recovery process completed.');
    }
}
