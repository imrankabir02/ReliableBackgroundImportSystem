# Monica CRM — Reliable Background Import System

**Envobyte Ltd. — Senior Backend Developer Assignment**  
**Author:** Mridha Imran Kabir  
**Branch:** `envobyte-assignment`  
**Date:** June 2026

---

## Table of Contents

- [How to Apply These Changes](#how-to-apply-these-changes)
- [Problem Analysis](#1-problem-analysis--current-import-flow)
- [Architecture](#2-architecture--redesigned-import-system)
- [API Endpoints](#3-api-endpoints)
- [Concurrency & Idempotency](#4-concurrency--idempotency)
- [Observability & Alerting](#5-observability--alerting)
- [ADR 1: Database vs Redis](#adr-1-database-polling-vs-redis-for-progress-tracking)
- [ADR 2: File Storage Strategy](#adr-2-file-storage--local-disk-with-storage-facade-abstraction)
- [Running Tests](#7-running-tests)
- [Files in This Repository](#8-repository-structure)

---

## How to Apply These Changes

This repository contains **only the files I created or modified** for the assignment. To set up the full working environment:

### Step 1: Clone and Set Up Monica CRM

```bash
git clone https://github.com/monicahq/monica.git
cd monica
git checkout main
```

Follow [Monica's setup documentation](https://github.com/monicahq/monica#contribute-as-a-developer) to get the base project running locally.

### Step 2: Copy My Changes

```bash
# From this submission repo, copy all files into the Monica project:
cp -r app/ /path/to/monica/
cp -r database/ /path/to/monica/
cp -r resources/ /path/to/monica/
cp -r tests/ /path/to/monica/
cp routes/api.php /path/to/monica/routes/
cp routes/console.php /path/to/monica/routes/
cp routes/web.php /path/to/monica/routes/
```

> **Note:** The `routes/` files are **full replacements** of the originals with my additions merged in. Patch files showing only my changes are available in `docs/*.patch`.

### Step 3: Run Migrations

```bash
cd /path/to/monica
php artisan migrate
php artisan queue:batches-table
php artisan migrate
```

### Step 4: Start Queue Worker

```bash
php artisan queue:work --tries=3
```

### Step 5: Run Tests

```bash
php artisan test --filter=ImportSystemTest
```

---

## 1. Problem Analysis — Current Import Flow

The existing Monica CRM import system processes contacts **synchronously** within the HTTP request cycle. Here is the current flow:

1. User navigates to the import page and selects a CSV or vCard file.
2. The file is uploaded via `POST` to the import controller.
3. The controller **parses the entire file in-memory** and iterates over every row.
4. For each row, a `Contact` record is created within the **same HTTP request**.
5. When processing completes (or crashes), the response is returned.

**Identified issues in the current implementation:**

| Problem | Impact |
|---------|--------|
| **Synchronous execution** | Files with 100+ contacts exceed PHP `max_execution_time`, causing 504/524 gateway timeouts |
| **Full in-memory loading** | Large CSV/vCard files are read entirely into memory, risking PHP memory limit exhaustion |
| **No progress feedback** | Users see a blocking spinner with no indication of progress, completion, or failure |
| **No error isolation** | A single bad row can abort the entire import — successfully imported rows may be lost |
| **No idempotency** | Re-uploading the same file creates duplicate contacts with no deduplication mechanism |
| **No recovery mechanism** | If the process crashes mid-import, there is no way to resume or retry |

**Key files investigated:**
- `app/Domains/Contact/Dav/Services/ImportVCard.php` — vCard parsing and contact creation
- `app/Domains/Contact/ManageContact/Services/CreateContact.php` — Contact creation service
- `database/migrations/*` — Existing schema (no `import_jobs` table existed)

### Issues Not Mentioned in Requirements (Independently Identified)

1. **No file storage persistence**: The original implementation relies on the temp upload path, which is cleaned up by PHP — if the request dies, the file is lost.
2. **No audit trail**: There's no record of who imported what, when, or what failed. This is critical for multi-tenant environments.
3. **BOM characters in CSV headers**: CSV files exported from Excel include UTF-8 BOM (`\xEF\xBB\xBF`) which breaks header matching. Our implementation strips BOM during parsing.

---

## 2. Architecture — Redesigned Import System

The redesigned system decouples file upload from processing using **Laravel's queue system** with the `Bus::batch()` API.

### High-Level Flow

```
User Upload (HTTP) — Target: < 500ms response
    │
    ├─ Validate file (type, size, vault ownership)
    ├─ Compute SHA-256 hash → check for duplicates
    ├─ Store file to disk (local/S3 via Storage facade)
    ├─ Create import_jobs record (status: pending)
    ├─ Dispatch DispatchImportBatchesJob to queue
    └─ Return 201 with job metadata

DispatchImportBatchesJob (Queue Worker)
    │
    ├─ Mark status → processing, set started_at
    ├─ Parse file into rows (streaming for CSV, split for vCard)
    ├─ Chunk rows into batches of 50
    └─ Dispatch ImportBatchJob × N via Bus::batch()

ImportBatchJob × N (Parallel/Sequential Queue Workers)
    │
    ├─ Check cancellation flag (Cache + DB + batch status)
    ├─ For each row:
    │   ├─ try: Create contact via CreateContact / ImportVCard
    │   └─ catch: Record error in import_errors table, continue
    ├─ Atomically increment processed_rows / failed_rows
    └─ On job-level crash: failed() → cancel batch → mark import failed

Bus::batch() Callbacks
    │
    ├─ then(): Mark completed (or failed if ALL rows failed)
    ├─ catch(): Mark failed on unrecoverable crash
    └─ finally(): Cleanup staged file from storage
```

### Database Schema — `import_jobs`

| Column | Type | Purpose |
|--------|------|---------|
| `id` | BigInt (PK) | Unique identifier |
| `account_id` | Foreign Key (UUID) | Multi-tenancy / data isolation / future sharding |
| `user_id` | Foreign Key (UUID) | Audit trail — who initiated the import |
| `filename` | String | Original uploaded filename for user reference |
| `file_path` | String | Location in storage (local disk or S3) |
| `storage_disk` | String | Storage disk identifier — enables local↔S3 switching |
| `file_hash` | String(64), Indexed | SHA-256 hash for idempotency / duplicate detection |
| `total_rows` | Integer | Row count after initial file parsing |
| `processed_rows` | Integer | Atomically incremented by batch jobs |
| `failed_rows` | Integer | Count of rows that failed validation |
| `status` | Enum, Indexed | `pending`, `processing`, `completed`, `failed`, `cancelled` |
| `started_at` | Timestamp | When processing began (used for ETA calculation) |
| `completed_at` | Timestamp | When processing finished |
| `cancelled_at` | Timestamp | When user cancelled (audit trail) |
| `created_at` | Timestamp | Record creation time |

**Additional columns justified:**
- `file_path` + `storage_disk`: Required for background workers to access the file after the HTTP request ends. Abstracted via Storage facade for local/S3 flexibility.
- `file_hash`: Enables idempotency checks without re-reading the file.
- `cancelled_at`: Extends the assignment's enum with a `cancelled` status for clearer audit trail (user-initiated vs system failure).

### Database Schema — `import_errors` (Normalized)

Instead of storing errors as a JSON column in `import_jobs`, errors are normalized into a separate `import_errors` table:

| Column | Type | Purpose |
|--------|------|---------|
| `id` | BigInt (PK) | Unique identifier |
| `import_job_id` | Foreign Key | References the parent import job |
| `row_number` | Integer | The original row number in the CSV/vCard file |
| `error_message` | Text | Human-readable error description |
| `raw_data` | JSON | The original row data (key-value pairs) |

**Why a separate table instead of JSON?**
- Efficient pagination for the `/api/import/:id/errors` endpoint
- No need to load ALL errors into memory for CSV generation
- Can index on `row_number` for faster lookups
- Scales better for imports with thousands of errors

### Key Design Decisions

- **Batch size of 50**: Balances memory usage per job (~2-5MB) against database connection hold time. At 10x scale (5,000 contacts), this produces 100 manageable queue jobs rather than 5,000 individual jobs.
- **`Bus::batch()` with `allowFailures()`**: Row-level errors are handled gracefully within each batch (try-catch per row). Only true job-level crashes (OOM, DB disconnect) trigger `failed()` which cancels remaining batches.
- **`$tries = 3`, `$maxExceptions = 1`**: Each batch job retries up to 3 times on transient failures, but permanent exceptions immediately trigger `failed()`.

---

## 3. API Endpoints

| Method | Path | Description |
|--------|------|-------------|
| `POST` | `/api/import` | Upload CSV/vCard, create import job, dispatch to queue |
| `GET` | `/api/import` | List recent imports (paginated, with status and progress %) |
| `GET` | `/api/import/:id` | Detailed status: progress %, ETA, processed/failed count, recent errors |
| `POST` | `/api/import/:id/cancel` | Cancel a running import — remaining batches won't execute |
| `GET` | `/api/import/:id/errors` | Paginated list of per-row errors with row number and message |
| `GET` | `/api/import/:id/errors.csv` | Download error CSV with original row data + error column |

### Sample: POST `/api/import` — Response `201 Created`

```json
{
  "data": {
    "id": 1,
    "filename": "contacts.csv",
    "total_rows": 0,
    "processed_rows": 0,
    "failed_rows": 0,
    "status": "pending",
    "created_at": "2026-06-03T12:00:00Z"
  }
}
```

### Sample: GET `/api/import/:id` — Response `200 OK`

```json
{
  "data": {
    "id": 1,
    "filename": "contacts.csv",
    "total_rows": 500,
    "processed_rows": 320,
    "failed_rows": 2,
    "status": "processing",
    "progress_pct": 64,
    "errors": [
      { "row": 42, "message": "Invalid email: 'not-an-email'" },
      { "row": 87, "message": "First name or last name is required." }
    ],
    "started_at": "2026-06-03T12:00:05Z",
    "estimated_remaining_sec": 45
  }
}
```

> **Performance note:** The progress endpoint queries only the `import_jobs` table (single PK lookup), ensuring <50ms response time. It does not query contact rows.

---

## 4. Concurrency & Idempotency

### Duplicate File Detection

When a user uploads a file, the system computes its SHA-256 hash and checks `import_jobs` for an existing job with the same hash under the same account. If found (in `pending`, `processing`, or `completed` status), a `409 Conflict` is returned with the existing job ID — no duplicate processing occurs.

**Trade-off considered:** We check by `account_id` + `file_hash`, not `user_id` + `file_hash`. This prevents duplicate imports even if different users in the same account upload the same file. If the business requires per-user deduplication only, the scope can be narrowed.

### Cancellation — Graceful Batch Stop

```
POST /api/import/:id/cancel
    │
    ├─ Set Cache flag: import:cancelled:{id} = true (TTL: 24h)
    ├─ Update import_jobs.status → 'cancelled'
    └─ Update import_jobs.cancelled_at → now()

ImportBatchJob (before each row):
    │
    ├─ Check: $this->batch()->cancelled()?
    ├─ Check: Cache::get("import:cancelled:{id}")?
    ├─ Check: DB import_jobs.status === 'cancelled'?
    └─ If any true → return immediately (don't process remaining rows)
```

Three-layer cancellation check ensures reliability even if Cache is cleared or the batch object loses state.

### Stuck Job Recovery

An Artisan command `import:recover-stuck` runs **hourly** via the Laravel scheduler:

```php
// routes/console.php
Schedule::command('import:recover-stuck', 'hourly');
```

It finds jobs stuck in `processing` or `pending` for >30 minutes with no progress, marks them as `failed`, and creates an audit error record.

---

## 5. Observability & Alerting

### Metrics Tracked

| Metric | Purpose |
|--------|---------|
| `import.started` | Count of imports initiated |
| `import.completed` | Count of successful imports |
| `import.failed` | Count of failed imports |
| `import.avg_time_per_row` | Performance trending (detect degradation) |
| `import.batch_failure_rate` | Queue worker stability indicator |
| `import.error_density` | `failed_rows / total_rows` per import |

### SQL: Detect Stuck Imports (>30 minutes in processing)

```sql
SELECT id, account_id, user_id, filename, status,
       total_rows, processed_rows, failed_rows,
       started_at, updated_at,
       TIMESTAMPDIFF(MINUTE, updated_at, NOW()) AS minutes_stuck
FROM import_jobs
WHERE status IN ('pending', 'processing')
  AND updated_at < DATE_SUB(NOW(), INTERVAL 30 MINUTE)
ORDER BY updated_at ASC;
```

### SQL: Alerting Rule — Failure Rate >20% in Last Hour

```sql
SELECT
    SUM(failed_rows) AS total_failed,
    SUM(total_rows) AS total_processed,
    ROUND(SUM(failed_rows) * 100.0 / NULLIF(SUM(total_rows), 0), 2) AS failure_rate_pct
FROM import_jobs
WHERE completed_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)
  AND status IN ('completed', 'failed')
HAVING failure_rate_pct > 20;
```

If this query returns rows, it indicates a systemic data quality or infrastructure problem. In production, this would trigger a Slack/PagerDuty alert via a scheduled Laravel command or Prometheus alerting rule.

### Error CSV Generation Logic

When a user requests `GET /api/import/:id/errors.csv`:

1. The `import_errors` table is queried (ordered by `row_number`).
2. Each error record contains `raw_data` (the original row as JSON) and `error_message`.
3. A `StreamedResponse` writes the CSV line-by-line to `php://output` — **no large in-memory buffer**.
4. The CSV headers are dynamically constructed from the first error's `raw_data` keys + `Row Number` + `Error Message`.

This approach reconstructs the original row data without re-reading the uploaded file (which may have been cleaned up after processing).

---

## 6. Architecture Decision Records (ADR)

### ADR 1: Database Polling vs Redis for Progress Tracking

**Decision:** Use database (`import_jobs` table) for progress tracking.

**Context:** Redis offers sub-millisecond reads, but Monica CRM is designed for self-hosted deployments where Redis may not be available or configured. The progress endpoint targets <50ms response time.

**Rationale:**
- **Persistence**: Import data serves as an audit trail. Database ensures durability across server restarts, Redis evictions, and infrastructure failures.
- **Simplicity**: No additional infrastructure dependency. The `import_jobs` table is already queried for listing imports — adding progress data to the same table avoids a split-brain scenario.
- **Performance**: A single-row primary key lookup on `import_jobs` comfortably meets the <50ms target, even on modest self-hosted hardware.
- **Atomic updates**: `$importJob->increment('processed_rows', $count)` uses SQL `UPDATE ... SET processed_rows = processed_rows + ?` which is atomic without application-level locking.

**Trade-off:** If polling frequency exceeds ~10 req/sec per import, we'd add a thin Redis cache in front with a 1-second TTL. For typical use (1-2 req/sec polling during imports), database is more than sufficient.

**Alternatives considered:**
- **Redis**: Faster reads, but adds infrastructure dependency and requires syncing state back to DB for persistence.
- **WebSocket/SSE**: Better UX (real-time), but significantly more complex infrastructure. Could be added later as an enhancement layer on top of database state.

### ADR 2: File Storage — Local Disk with Storage Facade Abstraction

**Decision:** Store uploaded files on disk (local by default) using Laravel's Storage facade, with a `storage_disk` column for runtime flexibility.

**Context:** The uploaded CSV/vCard file must persist from upload until all batches complete (potentially minutes). Storing it in the database as a BLOB would increase DB size and memory pressure during reads.

**Rationale:**
- **Memory efficiency**: Files are read via streaming (line-by-line for CSV), never loaded entirely into memory. This scales to multi-MB files without hitting PHP memory limits.
- **Scalability**: The `storage_disk` column allows switching to S3 via `.env` configuration — no code changes needed. Self-hosted instances use `local`; cloud deployments use `s3`.
- **Cleanup**: The `finally()` callback in `Bus::batch()` deletes the file after all batches complete, preventing storage bloat.
- **Abstraction**: Laravel's Storage facade means the same code works with local filesystem, S3, GCS, or any Flysystem adapter.

**Trade-off:** Local storage doesn't survive server migrations or horizontal scaling. For production SaaS deployments, S3 with lifecycle policies is recommended (configurable via `IMPORT_STORAGE_DISK=s3` in `.env`).

---

## 7. Running Tests

All automated tests are in `tests/Feature/ImportSystemTest.php` and cover:

| Test Case | What It Validates |
|-----------|-------------------|
| `it_can_list_import_jobs` | `GET /api/import` returns paginated list with correct structure |
| `it_can_upload_and_dispatch_import_job` | File upload creates DB record, dispatches queue job, returns 201 |
| `it_returns_existing_job_on_duplicate_hash` | Duplicate file upload returns 409 with existing job ID |
| `it_can_poll_import_job_details` | `GET /api/import/:id` returns progress %, ETA, errors |
| `it_can_cancel_an_import_job` | Cancel sets status + cache flag, returns confirmation |
| `it_can_list_import_errors_and_download_csv` | Error listing + CSV download with correct headers/content |
| `it_processes_batch_with_per_row_error_isolation` | Valid rows create contacts, invalid rows create error records, job continues |
| `it_marks_import_failed_when_all_rows_fail` | All rows fail → `failed_rows` incremented, 0 `processed_rows` |
| `it_recovers_stuck_import_jobs` | Stuck job recovery command marks old jobs as failed |

### Method 1: Using the Automated Verification Script (Recommended)

This repository includes a `verify.sh` script that automatically detects your environment and runs the tests.

If run **inside a subfolder of a Monica CRM repository**, it will:
1. Synchronize the submission files to their appropriate directories in the parent repository.
2. Prepare a local SQLite test database (`database-test.sqlite`).
3. Run migrations.
4. Execute the PHPUnit test suite.

If run in a **standalone environment**, it will fall back to Docker (Method 2).

To execute:
```bash
chmod +x verify.sh
./verify.sh
```

### Method 2: Isolated Docker Sandbox

You can run the tests in a completely clean, isolated environment using Docker and Docker Compose. This builds a container, clones a fresh Monica CRM repository, overlays the submission files, and runs the tests:

```bash
docker compose up --build --exit-code-from test-verifier
```

### Method 3: Manual Local Integration & Run

If you want to run the tests or the application manually in your local Monica CRM instance, follow these steps:

1. **Copy the files to their respective locations in the Monica CRM root directory**:
   ```bash
   cp -r app/* [path-to-monica-crm-root]/app/
   cp -r database/migrations/* [path-to-monica-crm-root]/database/migrations/
   cp -r resources/js/Pages/Vault/Import/* [path-to-monica-crm-root]/resources/js/Pages/Vault/Import/ 2>/dev/null || true
   cp -r tests/Feature/* [path-to-monica-crm-root]/tests/Feature/
   cp routes/api.php [path-to-monica-crm-root]/routes/api.php
   cp routes/console.php [path-to-monica-crm-root]/routes/console.php
   cp routes/web.php [path-to-monica-crm-root]/routes/web.php
   ```

2. **Navigate to the Monica CRM root directory and run migrations**:
   ```bash
   php artisan migrate
   ```

3. **Ensure the queue worker is running** (essential for processing the background import batch jobs):
   ```bash
   php artisan queue:work
   ```

4. **Execute the automated tests**:
   ```bash
   php artisan test --filter=ImportSystemTest
   ```

---

## 8. Repository Structure

This repository contains **only my changes** — not the full Monica CRM codebase, as per assignment instructions.

```
├── README.md                                          ← This file
├── app/
│   ├── Console/Commands/
│   │   └── RecoverStuckImports.php                    ← NEW: Artisan command for stuck job recovery
│   ├── Http/
│   │   ├── Controllers/
│   │   │   ├── ImportController.php                   ← NEW: API controller (6 endpoints)
│   │   │   └── ImportWebController.php                ← NEW: Web controller for Vue frontend
│   │   └── Requests/
│   │       └── ImportRequest.php                      ← NEW: Form request validation
│   ├── Jobs/
│   │   ├── DispatchImportBatchesJob.php                ← NEW: Master job (parse + dispatch batches)
│   │   └── ImportBatchJob.php                         ← NEW: Worker job (process 50-row batches)
│   └── Models/
│       ├── ImportJob.php                              ← NEW: Eloquent model
│       └── ImportError.php                            ← NEW: Eloquent model
├── database/migrations/
│   ├── 2026_06_06_053530_create_import_jobs_table.php  ← NEW: Schema migration
│   └── 2026_06_06_053530_create_import_errors_table.php ← NEW: Schema migration
├── resources/js/Pages/Vault/Import/
│   └── Index.vue                                      ← NEW: Frontend import UI with progress polling
├── routes/
│   ├── api.php                                        ← MODIFIED: Added 6 import API routes
│   ├── console.php                                    ← MODIFIED: Registered hourly stuck-job recovery
│   └── web.php                                        ← MODIFIED: Added import web route
├── tests/Feature/
│   └── ImportSystemTest.php                           ← NEW: 9 automated test cases
└── docs/
    ├── api_routes.patch                               ← Diff showing only my changes to api.php
    ├── console_routes.patch                           ← Diff showing only my changes to console.php
    └── web_routes.patch                               ← Diff showing only my changes to web.php
```

### Modified Files — What Changed

The `routes/` files are full replacements. To see **only my additions**, refer to the `.patch` files in `docs/`:

- `docs/api_routes.patch` — Added `ImportController` use statement + 6 API routes
- `docs/console_routes.patch` — Added `Schedule::command('import:recover-stuck', 'hourly')`
- `docs/web_routes.patch` — Added `ImportWebController` route under vault group
