<?php

namespace Tests\Feature;

use App\Models\ImportError;
use App\Models\ImportJob;
use App\Models\User;
use App\Models\Vault;
use App\Jobs\DispatchImportBatchesJob;
use App\Jobs\ImportBatchJob;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ImportSystemTest extends TestCase
{
    use DatabaseTransactions;

    protected User $user;
    protected Vault $vault;

    protected function setUp(): void
    {
        parent::setUp();

        // Create a user and vault using the built-in test helper
        $this->user = $this->createUser();
        $this->vault = $this->createVaultUser($this->user, Vault::PERMISSION_MANAGE);
    }

    #[Test]
    public function it_can_list_import_jobs()
    {
        // Create an import job
        ImportJob::create([
            'account_id' => $this->user->account_id,
            'user_id' => $this->user->id,
            'vault_id' => $this->vault->id,
            'filename' => 'contacts.csv',
            'file_path' => 'imports/contacts.csv',
            'file_hash' => 'dummyhash',
            'storage_disk' => 'local',
            'status' => ImportJob::STATUS_PENDING,
            'total_rows' => 0,
            'processed_rows' => 0,
            'failed_rows' => 0,
        ]);

        $response = $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/import');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'id',
                        'filename',
                        'status',
                        'total_rows',
                        'processed_rows',
                        'failed_rows',
                        'progress_pct',
                        'started_at',
                        'completed_at',
                        'created_at',
                        'updated_at',
                    ]
                ]
            ]);
    }

    #[Test]
    public function it_can_upload_and_dispatch_import_job()
    {
        Queue::fake();
        Storage::fake('local');

        $csvContent = "first_name,last_name\nJohn,Doe\nJane,Smith";
        $file = UploadedFile::fake()->createWithContent('contacts.csv', $csvContent);

        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/import', [
                'vault_id' => $this->vault->id,
                'file' => $file,
            ]);

        $response->assertStatus(201)
            ->assertJsonStructure([
                'data' => [
                    'id',
                    'filename',
                    'status',
                    'total_rows',
                    'processed_rows',
                    'failed_rows',
                ]
            ]);

        $jobId = $response->json('data.id');
        $this->assertDatabaseHas('import_jobs', [
            'id' => $jobId,
            'filename' => 'contacts.csv',
            'status' => ImportJob::STATUS_PENDING,
        ]);

        Queue::assertPushed(DispatchImportBatchesJob::class);
    }

    #[Test]
    public function it_returns_existing_job_on_duplicate_hash()
    {
        Storage::fake('local');

        $csvContent = "first_name,last_name\nJohn,Doe";
        $hash = hash('sha256', $csvContent);

        $existingJob = ImportJob::create([
            'account_id' => $this->user->account_id,
            'user_id' => $this->user->id,
            'vault_id' => $this->vault->id,
            'filename' => 'contacts.csv',
            'file_path' => 'imports/contacts.csv',
            'file_hash' => $hash,
            'storage_disk' => 'local',
            'status' => ImportJob::STATUS_PENDING,
        ]);

        $file = UploadedFile::fake()->createWithContent('contacts.csv', $csvContent);

        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/import', [
                'vault_id' => $this->vault->id,
                'file' => $file,
            ]);

        $response->assertStatus(409)
            ->assertJson([
                'job_id' => $existingJob->id,
            ]);
    }

    #[Test]
    public function it_can_poll_import_job_details()
    {
        $job = ImportJob::create([
            'account_id' => $this->user->account_id,
            'user_id' => $this->user->id,
            'vault_id' => $this->vault->id,
            'filename' => 'contacts.csv',
            'file_path' => 'imports/contacts.csv',
            'file_hash' => 'hash123',
            'storage_disk' => 'local',
            'status' => ImportJob::STATUS_PROCESSING,
            'total_rows' => 100,
            'processed_rows' => 40,
            'failed_rows' => 10,
            'started_at' => now()->subSeconds(10),
        ]);

        $response = $this->actingAs($this->user, 'sanctum')
            ->getJson("/api/import/{$job->id}");

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    'id',
                    'filename',
                    'total_rows',
                    'processed_rows',
                    'failed_rows',
                    'status',
                    'progress_pct',
                    'errors',
                    'started_at',
                    'estimated_remaining_sec',
                ]
            ]);
    }

    #[Test]
    public function it_can_cancel_an_import_job()
    {
        $job = ImportJob::create([
            'account_id' => $this->user->account_id,
            'user_id' => $this->user->id,
            'vault_id' => $this->vault->id,
            'filename' => 'contacts.csv',
            'file_path' => 'imports/contacts.csv',
            'file_hash' => 'hash456',
            'storage_disk' => 'local',
            'status' => ImportJob::STATUS_PROCESSING,
        ]);

        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/import/{$job->id}/cancel");

        $response->assertStatus(200)
            ->assertJson([
                'data' => [
                    'id' => $job->id,
                    'status' => ImportJob::STATUS_CANCELLED,
                ]
            ]);

        $this->assertEquals(ImportJob::STATUS_CANCELLED, $job->fresh()->status);
        $this->assertTrue(Cache::has("import:cancelled:{$job->id}"));
    }

    #[Test]
    public function it_can_list_import_errors_and_download_csv()
    {
        $job = ImportJob::create([
            'account_id' => $this->user->account_id,
            'user_id' => $this->user->id,
            'vault_id' => $this->vault->id,
            'filename' => 'contacts.csv',
            'file_path' => 'imports/contacts.csv',
            'file_hash' => 'hash789',
            'storage_disk' => 'local',
            'status' => ImportJob::STATUS_FAILED,
        ]);

        ImportError::create([
            'import_job_id' => $job->id,
            'row_number' => 3,
            'error_message' => 'Missing last name.',
            'raw_data' => ['first_name' => 'Alice'],
        ]);

        // 1. Check error details endpoint
        $response = $this->actingAs($this->user, 'sanctum')
            ->getJson("/api/import/{$job->id}/errors");

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'row_number',
                        'error_message',
                        'raw_data',
                    ]
                ]
            ]);

        // 2. Check errors CSV download
        $downloadResponse = $this->actingAs($this->user, 'sanctum')
            ->get("/api/import/{$job->id}/errors.csv");

        $downloadResponse->assertStatus(200)
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->assertHeader('Content-Disposition', 'attachment; filename="import_errors_' . $job->id . '.csv"');

        $content = $downloadResponse->streamedContent();
        $this->assertStringContainsString('Row Number', $content);
        $this->assertStringContainsString('Error Message', $content);
        $this->assertStringContainsString('Missing last name.', $content);
    }

    #[Test]
    public function it_processes_batch_with_per_row_error_isolation()
    {
        // Arrange: Create an import job in processing state
        $importJob = ImportJob::create([
            'account_id' => $this->user->account_id,
            'user_id' => $this->user->id,
            'vault_id' => $this->vault->id,
            'filename' => 'mixed_contacts.csv',
            'file_path' => 'imports/mixed_contacts.csv',
            'file_hash' => 'batchhash1',
            'storage_disk' => 'local',
            'status' => ImportJob::STATUS_PROCESSING,
            'total_rows' => 3,
            'processed_rows' => 0,
            'failed_rows' => 0,
            'started_at' => now(),
        ]);

        // Rows: 2 valid + 1 invalid (missing both first_name and last_name)
        $chunk = [
            ['first_name' => 'Alice', 'last_name' => 'Smith'],
            ['first_name' => '', 'last_name' => ''],  // Invalid — will throw exception
            ['first_name' => 'Bob', 'last_name' => 'Jones'],
        ];

        // Act: Run the batch job directly (not via queue)
        $batchJob = new ImportBatchJob($importJob->id, $this->vault->id, $chunk, 2);
        $batchJob->handle();

        // Assert: Refresh counters
        $importJob->refresh();

        // 2 valid rows should be processed
        $this->assertEquals(2, $importJob->processed_rows);

        // 1 invalid row should be recorded as failed
        $this->assertEquals(1, $importJob->failed_rows);

        // Error should be recorded in import_errors table with correct row number
        $this->assertDatabaseHas('import_errors', [
            'import_job_id' => $importJob->id,
            'row_number' => 3, // row 2 (start) + index 1 = row 3
        ]);

        // Verify actual contacts were created in the database
        $this->assertDatabaseHas('contacts', [
            'vault_id' => $this->vault->id,
            'first_name' => 'Alice',
            'last_name' => 'Smith',
        ]);
        $this->assertDatabaseHas('contacts', [
            'vault_id' => $this->vault->id,
            'first_name' => 'Bob',
            'last_name' => 'Jones',
        ]);
    }

    #[Test]
    public function it_marks_import_failed_when_all_rows_fail()
    {
        // Arrange: Create an import job
        $importJob = ImportJob::create([
            'account_id' => $this->user->account_id,
            'user_id' => $this->user->id,
            'vault_id' => $this->vault->id,
            'filename' => 'bad_contacts.csv',
            'file_path' => 'imports/bad_contacts.csv',
            'file_hash' => 'batchhash2',
            'storage_disk' => 'local',
            'status' => ImportJob::STATUS_PROCESSING,
            'total_rows' => 2,
            'processed_rows' => 0,
            'failed_rows' => 0,
            'started_at' => now(),
        ]);

        // ALL rows invalid (missing both name fields)
        $chunk = [
            ['first_name' => '', 'last_name' => ''],
            ['first_name' => '', 'last_name' => ''],
        ];

        // Act: Run the batch job
        $batchJob = new ImportBatchJob($importJob->id, $this->vault->id, $chunk, 2);
        $batchJob->handle();

        // Assert
        $importJob->refresh();
        $this->assertEquals(0, $importJob->processed_rows);
        $this->assertEquals(2, $importJob->failed_rows);

        // Verify both errors recorded
        $this->assertEquals(2, ImportError::where('import_job_id', $importJob->id)->count());
    }

    #[Test]
    public function it_recovers_stuck_import_jobs()
    {
        $stuckJob = ImportJob::create([
            'account_id' => $this->user->account_id,
            'user_id' => $this->user->id,
            'vault_id' => $this->vault->id,
            'filename' => 'contacts.csv',
            'file_path' => 'imports/contacts.csv',
            'file_hash' => 'stuckhash',
            'storage_disk' => 'local',
            'status' => ImportJob::STATUS_PROCESSING,
            'updated_at' => now()->subMinutes(35),
        ]);

        // Bypass timestamps model behavior to keep the 35 minutes ago updatedAt
        $stuckJob->timestamps = false;
        $stuckJob->updated_at = now()->subMinutes(35);
        $stuckJob->save();

        $this->artisan('import:recover-stuck')
            ->assertExitCode(0);

        $this->assertEquals(ImportJob::STATUS_FAILED, $stuckJob->fresh()->status);
        $this->assertDatabaseHas('import_errors', [
            'import_job_id' => $stuckJob->id,
            'row_number' => 0,
            'error_message' => 'Import job timed out or got stuck in queue and was automatically recovered.',
        ]);
    }
}

