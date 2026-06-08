<?php

namespace App\Http\Controllers;

use App\Http\Requests\ImportRequest;
use App\Models\ImportError;
use App\Models\ImportJob;
use App\Jobs\DispatchImportBatchesJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ImportController extends ApiController
{
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Display a listing of the import jobs.
     */
    public function index(Request $request): JsonResponse
    {
        $jobs = ImportJob::where('account_id', $request->user()->account_id)
            ->where('user_id', $request->user()->id)
            ->orderBy('created_at', 'desc')
            ->paginate($this->getLimitPerPage());

        $items = collect($jobs->items())->map(function ($job) {
            $data = $job->toArray();
            $data['progress_pct'] = $job->total_rows > 0
                ? (int) round(($job->processed_rows / $job->total_rows) * 100)
                : 0;
            return $data;
        });

        return $this->respond([
            'data' => $items,
            'meta' => [
                'current_page' => $jobs->currentPage(),
                'last_page' => $jobs->lastPage(),
                'per_page' => $jobs->perPage(),
                'total' => $jobs->total(),
            ],
        ]);
    }

    /**
     * Ingest and stage a contact import file.
     */
    public function store(ImportRequest $request): JsonResponse
    {
        $file = $request->file('file');
        $vaultId = $request->input('vault_id');

        // Calculate file hash for idempotency
        $fileHash = hash_file('sha256', $file->getRealPath());

        // Check for duplicates
        $existingJob = ImportJob::where('account_id', $request->user()->account_id)
            ->where('file_hash', $fileHash)
            ->whereIn('status', [ImportJob::STATUS_PENDING, ImportJob::STATUS_PROCESSING, ImportJob::STATUS_COMPLETED])
            ->first();

        if ($existingJob) {
            return response()->json([
                'error' => 'A duplicate import job is already in progress or completed.',
                'job_id' => $existingJob->id,
                'status' => $existingJob->status,
            ], 409);
        }

        // Store the staged file
        $storagePath = $file->store('imports', 'local');

        // Create the import job
        $importJob = ImportJob::create([
            'account_id' => $request->user()->account_id,
            'user_id' => $request->user()->id,
            'filename' => $file->getClientOriginalName(),
            'file_path' => $storagePath,
            'storage_disk' => 'local',
            'file_hash' => $fileHash,
            'total_rows' => 0,
            'processed_rows' => 0,
            'failed_rows' => 0,
            'status' => ImportJob::STATUS_PENDING,
        ]);

        // Dispatch background batch orchestrator job
        DispatchImportBatchesJob::dispatch($importJob, $vaultId);

        return response()->json([
            'data' => [
                'id' => $importJob->id,
                'filename' => $importJob->filename,
                'status' => $importJob->status,
                'total_rows' => $importJob->total_rows,
                'processed_rows' => $importJob->processed_rows,
                'failed_rows' => $importJob->failed_rows,
                'started_at' => $importJob->started_at?->toIso8601String(),
                'completed_at' => $importJob->completed_at?->toIso8601String(),
                'created_at' => $importJob->created_at->toIso8601String(),
                'updated_at' => $importJob->updated_at->toIso8601String(),
            ]
        ], 201);
    }

    /**
     * Retrieve status and progress metrics of a specific job.
     */
    public function show(Request $request, string $id): JsonResponse
    {
        $importJob = ImportJob::where('account_id', $request->user()->account_id)
            ->where('user_id', $request->user()->id)
            ->findOrFail($id);

        $startedAt = $importJob->started_at;
        $completedAt = $importJob->completed_at ?? $importJob->cancelled_at ?? now();

        $executionTime = 0;
        if ($startedAt) {
            $executionTime = max(0, $startedAt->diffInSeconds($completedAt));
        }

        $processingRate = 0;
        if ($executionTime > 0 && $importJob->processed_rows > 0) {
            $processingRate = round($importJob->processed_rows / $executionTime, 2);
        }

        $estimatedRemainingSeconds = 0;
        if ($processingRate > 0 && $importJob->status === ImportJob::STATUS_PROCESSING) {
            $remainingRows = max(0, $importJob->total_rows - $importJob->processed_rows);
            $estimatedRemainingSeconds = round($remainingRows / $processingRate, 2);
        }

        $progressPct = 0;
        if ($importJob->total_rows > 0) {
            $progressPct = (int) round(($importJob->processed_rows / $importJob->total_rows) * 100);
        }

        $latestErrors = $importJob->errors()
            ->orderBy('row_number', 'asc')
            ->limit(5)
            ->get()
            ->map(function ($error) {
                return [
                    'row' => $error->row_number,
                    'message' => $error->error_message,
                ];
            });

        return $this->respond([
            'data' => [
                'id' => $importJob->id,
                'filename' => $importJob->filename,
                'total_rows' => $importJob->total_rows,
                'processed_rows' => $importJob->processed_rows,
                'failed_rows' => $importJob->failed_rows,
                'status' => $importJob->status,
                'progress_pct' => $progressPct,
                'errors' => $latestErrors,
                'started_at' => $importJob->started_at?->toIso8601String(),
                'estimated_remaining_sec' => (int) $estimatedRemainingSeconds,
            ]
        ]);
    }

    /**
     * Cancel an active import.
     */
    public function cancel(Request $request, string $id): JsonResponse
    {
        $importJob = ImportJob::where('account_id', $request->user()->account_id)
            ->where('user_id', $request->user()->id)
            ->findOrFail($id);

        if (!in_array($importJob->status, [ImportJob::STATUS_PENDING, ImportJob::STATUS_PROCESSING])) {
            return $this->respondInvalidParameters('Only pending or processing imports can be cancelled.');
        }

        // Set cancellation cache flag
        Cache::put("import:cancelled:{$id}", true, 86400);

        $importJob->update([
            'status' => ImportJob::STATUS_CANCELLED,
            'cancelled_at' => now(),
        ]);

        return $this->respond([
            'data' => [
                'id' => $importJob->id,
                'status' => $importJob->status,
                'cancelled_at' => $importJob->cancelled_at->toIso8601String(),
            ]
        ]);
    }

    /**
     * Display a listing of errors for a specific job.
     */
    public function errors(Request $request, string $id): JsonResponse
    {
        $importJob = ImportJob::where('account_id', $request->user()->account_id)
            ->where('user_id', $request->user()->id)
            ->findOrFail($id);

        $errors = $importJob->errors()
            ->orderBy('row_number', 'asc')
            ->paginate($this->getLimitPerPage());

        return $this->respond([
            'data' => $errors->items(),
            'meta' => [
                'current_page' => $errors->currentPage(),
                'last_page' => $errors->lastPage(),
                'per_page' => $errors->perPage(),
                'total' => $errors->total(),
            ],
        ]);
    }

    /**
     * Export all errors for a specific job as CSV.
     */
    public function downloadErrorCsv(Request $request, string $id): StreamedResponse
    {
        $importJob = ImportJob::where('account_id', $request->user()->account_id)
            ->where('user_id', $request->user()->id)
            ->findOrFail($id);

        $errors = $importJob->errors()->orderBy('row_number', 'asc')->get();

        return new StreamedResponse(function () use ($errors) {
            $handle = fopen('php://output', 'w');

            // Header mapping: Row, Error Message, followed by whatever keys are in the raw_data
            $headers = ['Row Number', 'Error Message'];
            $rawDataKeys = [];

            if ($errors->isNotEmpty() && is_array($errors->first()->raw_data)) {
                $rawDataKeys = array_keys($errors->first()->raw_data);
                $headers = array_merge($headers, $rawDataKeys);
            }

            fputcsv($handle, $headers);

            foreach ($errors as $error) {
                $row = [$error->row_number, $error->error_message];
                foreach ($rawDataKeys as $key) {
                    $row[] = $error->raw_data[$key] ?? '';
                }
                fputcsv($handle, $row);
            }

            fclose($handle);
        }, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="import_errors_' . $id . '.csv"',
        ]);
    }
}
