<p align="center">

![Monica’s Logo](https://user-images.githubusercontent.com/61099/242266547-63d98bd9-35f3-4dfe-92f4-a4a8dd75aa5c.png)

</p>
<h1 align="center">Document your life</h1>

<div align="center">

[![Docker pulls](https://img.shields.io/docker/pulls/library/monica)](https://hub.docker.com/_/monica/)
![Lines of code](https://sloc.xyz/github/monicahq/monica/)
[![Code coverage](https://img.shields.io/sonar/coverage/monica?server=https%3A%2F%2Fsonarcloud.io&style=flat-square&label=Coverage%20Status)](https://sonarcloud.io/project/activity?custom_metrics=coverage&graph=custom&id=monica)
[![License](https://img.shields.io/github/license/monicahq/monica)](https://github.com/monicahq/monica/blob/main/LICENSE.md)

</div>

<p align="center">
  <a href="https://docs.monicahq.com">Docs</a>
  -
  <a href="https://github.com/monicahq/monica/issues/new?assignees=&amp;labels=bug&amp;template=bug_report.md">Bug report</a>
</p>

> [!NOTE]
> **Envobyte assignment (branch `envobyte-assignment`).** This README is the full deliverable for a
> **Reliable Background Import System** for contacts — queued batch processing, a progress-tracking
> API, per-row error isolation, idempotency, crash recovery, and observability. Approach, assumptions,
> trade-offs, test instructions, and the ADRs are all inline below.

---

# Reliable Background Import System — Monica CRM

A queued, batch-based importer that turns a contact upload (CSV / vCard) into a background job,
tracks live progress through a read-only API, isolates per-row errors, is idempotent on re-upload,
and self-recovers from crashed workers. Everything is **additive**, lives under
`app/Domains/Contact/Import/`, and is gated by the `IMPORT_ENABLED` flag — rollback is flipping one
boolean.

## Approach

`POST /api/import` validates the upload, stores the raw file on disk, writes an `import_jobs` row in
`pending`, dispatches an orchestrator job, and returns **201 in <500 ms** — no contact rows are
touched on the request thread. The orchestrator (`ProcessContactImport`) parses the file **once**,
splits rows into chunks of `IMPORT_BATCH_SIZE` (50), and runs them as a Laravel **Bus batch** of
`ProcessImportBatch` jobs. Each batch job processes its rows in a per-row `try/catch`: good rows
become contacts and bump `processed_rows`; bad rows are written to `import_job_errors` (with their
original data) and bump `failed_rows` — a bad row never fails the batch, only a thrown infrastructure
error does. Counters use **atomic SQL increments** so parallel workers don't clobber each other, and
every batch stamps `heartbeat_at`. Status reads (`GET /api/import/:id`) touch only the single
`import_jobs` row (**<50 ms**) and never the contacts. A scheduled `imports:recover-stuck` fails
imports whose heartbeat stalls, so a crashed worker can't strand a job in `processing`.

### Lifecycle

```
pending ──► processing ──┬─► completed   (all batches ran; some rows may have failed)
                         ├─► failed      (a batch threw, or every row failed)
                         └─► cancelled   (user cancelled; in-flight batch stops at next row)
```

1. **Upload (`POST /api/import`)** — `StoreImportRequest` validates the file/vault, `StartContactImport`
   stores the raw file on disk, computes a SHA-256 (duplicate guard → 409), does a quick row count,
   writes an `ImportJob` in `pending`, and dispatches `ProcessContactImport`. Returns **201 in <500ms**;
   no contact rows are touched yet.
2. **Orchestrate (`ProcessContactImport`)** — parses the file once, chunks rows into groups of
   `IMPORT_BATCH_SIZE` (50), and dispatches a `Bus::batch([...ProcessImportBatch])` with
   `then`/`catch`/`finally` callbacks. Stamps `started_at`, `batch_id`, status → `processing`.
3. **Process batches (`ProcessImportBatch` × M)** — each job processes 50 rows. **Per-row `try/catch`**:
   valid rows → `ImportContactRow` creates the contact (+ email/phone) and `processed_rows++`; invalid
   rows → an `import_job_errors` row (with the original `raw` data) and `failed_rows++`. Counters use
   **atomic SQL increments**; each batch updates `heartbeat_at`. A bad row never fails the batch — only a
   thrown (infrastructure) error does, which cancels the remaining batches.
4. **Finalize** — the batch `then`/`catch` sets the terminal status and `completed_at`.
   `failed_rows === total_rows` ⇒ `failed`, otherwise `completed`.
5. **Observe** — `GET /api/import/:id` reads only the single `import_jobs` row (**<50ms**) for live
   progress; `GET /api/import/:id/errors[.csv]` paginate/stream the per-row failures.
6. **Cancel / recover** — `POST /api/import/:id/cancel` cancels the Bus batch; the scheduled
   `imports:recover-stuck` fails imports whose `heartbeat_at` is older than `IMPORT_STUCK_AFTER_MINUTES`.

## Quick start — running the feature

### Requirements

| Tool | Version | Notes |
|------|---------|-------|
| PHP | `^8.3` | see `composer.json` |
| Composer | 2.x | PHP deps |
| Node + Yarn | Node 18+ | front-end assets |
| Database | MySQL 8 / MariaDB / SQLite | SQLite is fine for local + tests |
| Queue driver | database / redis | **required** — imports run on the queue |

### First-time setup

```bash
# 1. install dependencies
composer install
yarn install && yarn run build

# 2. environment
cp .env.example .env
php artisan key:generate

# 3. configure DB + queue in .env, then create the schema
php artisan migrate

# (optional) seed demo data
php artisan db:seed
```

Relevant `.env` keys for this feature (all have safe defaults — see `config/import.php`):

```dotenv
QUEUE_CONNECTION=database     # MUST be a real queue (not "sync") to get async imports
IMPORT_ENABLED=true           # master feature flag; false => routes 404, nothing dispatched
IMPORT_BATCH_SIZE=50          # rows per batch job
IMPORT_MAX_FILE_SIZE_KB=20480 # 20 MB upload cap
IMPORT_DISK=local             # where raw uploads are stored (local in dev, s3 in prod)
IMPORT_DUPLICATE_WINDOW_MINUTES=1440
IMPORT_STUCK_AFTER_MINUTES=30
```

### Running it (three processes)

The import system is **asynchronous**, so a queue worker and the scheduler must be running alongside
the web server — otherwise uploads stay `pending` forever.

```bash
# terminal 1 — web server / API
php artisan serve

# terminal 2 — queue worker (processes the import jobs & batches)
php artisan queue:work

# terminal 3 — scheduler (drives imports:recover-stuck every 5 min)
php artisan schedule:work
```

> Production uses the standard Monica Docker image / Horizon; the three concerns above map to the
> web container, the queue worker, and the cron container.

### Smoke-test an import end to end

```bash
# start an import (multipart upload)
curl -s -X POST http://localhost:8000/api/import \
  -H "Authorization: Bearer <SANCTUM_TOKEN>" \
  -F "file=@contacts.csv" \
  -F "vault_id=<VAULT_UUID>" | jq

# poll status (fast, single-row read)
curl -s http://localhost:8000/api/import/<IMPORT_ID> \
  -H "Authorization: Bearer <SANCTUM_TOKEN>" | jq '.data | {status, processed_rows, failed_rows, total_rows}'

# download the failed rows once finished
curl -s http://localhost:8000/api/import/<IMPORT_ID>/errors.csv \
  -H "Authorization: Bearer <SANCTUM_TOKEN>" -o contacts-errors.csv
```

A minimal `contacts.csv`:

```csv
name,email,phone
Ada Lovelace,ada@example.com,+15550001
Grace Hopper,grace@example.com,+15550002
```

## What changed (changeset summary)

Everything is **additive** and isolated under `app/Domains/Contact/Import/` behind the
`IMPORT_ENABLED` flag — no existing schema or behaviour is modified. Rollback = flip the flag.

| Area | Added |
|------|-------|
| **Config** | `config/import.php` — feature flag + all tunables |
| **Migrations** | `import_jobs`, `import_job_errors` (additive, reversible `down()`) |
| **Models** | `app/Models/ImportJob.php`, `app/Models/ImportJobError.php` |
| **Parsers** | `CsvContactParser`, `VCardContactParser` behind `ContactImportParser` + `ParserFactory` |
| **Jobs** | `ProcessContactImport` (orchestrator) + `ProcessImportBatch` (per-50-row worker) |
| **Services** | `StartContactImport`, `CancelContactImport`, `ImportContactRow`, `GenerateImportErrorCsv` |
| **HTTP API** | `ImportController` + `StoreImportRequest` + `ImportJobResource` / `ImportJobErrorResource` |
| **Console** | `imports:recover-stuck` (scheduled every 5 min) for crash recovery |
| **Routes** | guarded block in `routes/api.php`; schedule entry in `routes/console.php` |
| **Tests** | `tests/Unit/Domains/Contact/Import/**` (20 passing) |

A full file map is in the [File map](#file-map) section.

## Architecture

```
POST /api/import (multipart)
      │  validate · store file · count rows · create ImportJob(pending) · dispatch
      ▼  (<500ms, no contact rows touched)
ProcessContactImport  ── orchestrator job
      │  parse file → rows → chunks of N(=50)
      │  Bus::batch([ ProcessImportBatch, ProcessImportBatch, ... ])
      │      ->then(markCompleted) ->catch(markFailed) ->finally(stamp)
      ▼
ProcessImportBatch × M ── one job per 50 rows
      │  if cancelled → return
      │  per-row try/catch → ImportContactRow service
      │  success: create Contact (+email/phone)   failure: record ImportJobError
      │  atomic increment processed_rows / failed_rows · heartbeat
      ▼
GET /api/import/:id   (reads ONLY the import_jobs row → <50ms)
```

Key design points:

- **Parse once, in the orchestrator.** Rows are chunked and the row payloads are handed to batch
  jobs. Batch jobs never re-read the file (cheaper, and the file can be deleted earlier). Trade-off
  discussed in [ADR-3](#adr-3--parse-once-in-the-orchestrator-vs-stream-per-batch).
- **Laravel Bus Batches** give us cancellation, `then/catch/finally`, and progress primitives for
  free, and `queue:prune-batches` already runs in Monica's scheduler.
- **Error isolation lives in the batch job** (per-row `try/catch`), so a bad row never fails the
  batch. A *thrown* exception means an infrastructure crash → the batch fails → remaining batches are
  cancelled → import marked `failed`.
- **Batch callbacks use static closures** (no `$this`). A `$this`-bound `then`/`catch`/`finally` drags
  the running worker's console graph into `SerializableClosure` and crashes on unserialize (the
  `InputArgument::$suggestedValues` type error) on a real, non-sync queue.
- **Everything is behind a feature flag** (`config('import.enabled')`) and isolated in
  `app/Domains/Contact/Import/`, so it is trivial to remove.

## Database schema

### `import_jobs`

| Column | Type | Purpose |
|--------|------|---------|
| `id` | uuid (pk) | Matches Monica's UUID convention |
| `account_id` | uuid (fk) | Scoping / sharding |
| `user_id` | uuid (fk) | Who initiated |
| `vault_id` | uuid (fk) | Contacts must land in a vault; needed for permission checks |
| `filename` | string | Original uploaded name (for display) |
| `format` | enum(`csv`,`vcard`) | Selects the parser/importer |
| `file_disk` / `file_path` | string | Where the raw upload lives (local/S3); not stored in DB. See [ADR-2](#adr-2--store-the-raw-file-on-disk-not-in-the-database) |
| `file_hash` | string(64), indexed | SHA-256 for duplicate detection (see [Concurrency & idempotency](#concurrency--idempotency)) |
| `total_rows` | unsigned int | Count after parsing |
| `processed_rows` | unsigned int | Incremented atomically by batch jobs |
| `failed_rows` | unsigned int | Incremented atomically by batch jobs |
| `status` | enum | `pending · processing · completed · failed · cancelled` |
| `errors` | json | **Sample** of the most recent N row errors, for the fast detail endpoint |
| `error_message` | string null | Fatal/infrastructure error (parse failure, crash) |
| `batch_id` | string null | Laravel `job_batches.id`, for cancellation & recovery |
| `started_at` | timestamp null | When processing began |
| `completed_at` | timestamp null | When it finished (any terminal state) |
| `heartbeat_at` | timestamp null | Last time a batch made progress; drives stuck detection |
| `cancelled_at` | timestamp null | When a cancel was requested |
| `created_at/updated_at` | timestamps | |

**Indexes:** `(account_id, status)` for the list endpoint, `(status, heartbeat_at)` for stuck
detection, `(file_hash)` for idempotency.

### `import_job_errors` — per-row errors (separate table)

| Column | Type | Purpose |
|--------|------|---------|
| `id` | bigint (pk) | |
| `import_job_id` | uuid (fk, indexed, cascade) | |
| `row_number` | unsigned int | 1-based source row |
| `raw` | json | **Original row data**, so we can rebuild the error CSV without re-reading the upload |
| `message` | string | Human-readable reason |
| `created_at` | timestamp | |

Why a separate table and not just `import_jobs.errors` JSON? See
[ADR-4](#adr-4--per-row-errors-in-a-child-table-not-only-a-json-column). The JSON column is kept as a
small *sample* (default 20) for the `<50ms` detail endpoint; the full, paginated, downloadable list
comes from this table.

## API

All routes are under `auth:sanctum`, ability-guarded (`read`/`write`), and behind the feature flag.

| Method | Path | Notes |
|--------|------|-------|
| `POST` | `/api/import` | `multipart/form-data`: `file`, `vault_id`, optional `format`. Validates, stores, counts, creates `ImportJob(pending)`, dispatches. **201**, returns the job. Target **<500ms**. |
| `GET` | `/api/import` | Paginated list for the user (`page`, `limit`). Reads only `import_jobs`. |
| `GET` | `/api/import/:id` | Detailed status + `progress_pct`, `estimated_remaining_sec`, recent `errors`. Reads **only** the `import_jobs` row → **<50ms**. |
| `POST` | `/api/import/:id/cancel` | Sets `cancelled`, cancels the Bus batch; running batch exits at the next row, no new batches start. |
| `GET` | `/api/import/:id/errors` | Paginated per-row errors (`row`, `message`). |
| `GET` | `/api/import/:id/errors.csv` | Streamed CSV: original columns **+ `error`** column. |

Response shapes are produced by `ImportJobResource` / `ImportJobErrorResource`.

## Batch processing & error isolation

- Batch size is **`config('import.batch_size')`, default 50** — see [ADR-5](#adr-5--batch-size--50).
- Within `ProcessImportBatch`, each row is processed in its own `try/catch`:
  - **valid** → `ImportContactRow` creates the contact (+ email/phone); `processed_rows++`.
  - **invalid** (bad email, missing name, …) → caught, written to `import_job_errors` with the raw
    row, `processed_rows++` **and** `failed_rows++`. The batch keeps going.
- Counters are updated with **atomic SQL increments** (`->increment()`), so concurrent batches on
  multiple workers don't clobber each other.
- Final status (set in the batch `then`/`catch` callbacks):
  - `completed` — batches finished. (Even if some rows failed.)
  - `completed` **but** if `failed_rows === total_rows` (every row failed) → `failed`.
  - `failed` — a batch *threw* (crash) → remaining batches cancelled.

**Error CSV reconstruction.** Because each `import_job_errors.raw` holds the original row, the CSV is
rebuilt directly from the DB — no need to re-read or re-parse the upload (which may be gone):

```php
$columns = $this->errorCsvColumns($importJob); // union of keys across raw rows
fputcsv($out, [...$columns, 'error']);
$importJob->errors()->orderBy('row_number')->lazy()->each(function ($e) use ($out, $columns) {
    $row = collect($columns)->map(fn ($c) => data_get($e->raw, $c))->all();
    fputcsv($out, [...$row, $e->message]);
});
```

## Concurrency & idempotency

- **Duplicate uploads.** On upload we compute **SHA-256 of the file content**. If a *non-failed*
  import for the same `(account_id, vault_id, file_hash)` exists within
  `config('import.duplicate_window_minutes')` (default 1440 / 24h), we **reject with 409** and point
  at the existing job. Configurable / disable-able. Chosen over filename+size+date because content
  hashing is collision-resistant and rename-proof. See [ADR-6](#adr-6--idempotency-via-content-hash).
- **Crashed batch (stuck `processing`).** Each batch updates `heartbeat_at`. The scheduled command
  `imports:recover-stuck` finds imports `processing` with `heartbeat_at` older than
  `config('import.stuck_after_minutes')` (default 30) and whose Bus batch is finished/gone, and marks
  them `failed` with a clear `error_message`. Bus-batch job retries (`tries`/`backoff`) handle
  transient batch failures before that.
- **Cancel while running.** `cancel` sets `status=cancelled`, `cancelled_at`, and calls
  `$batch->cancel()`. `ProcessImportBatch` checks `batch()->cancelled()` **and** re-reads the import
  status at the top of the loop, so the in-flight batch stops at the next row and no queued batch
  does any work.

## Observability & alerting

**Metrics to emit** (counters/histograms — wire to StatsD/Prometheus):
`import.started`, `import.completed`, `import.failed`, `import.cancelled`, `import.row.failed`,
`import.batch.failed`, histogram `import.duration_seconds`, histogram `import.row_ms`.

**Stuck imports (>30 min in `processing`):**
```sql
SELECT id, account_id, filename, processed_rows, total_rows,
       TIMESTAMPDIFF(MINUTE, COALESCE(heartbeat_at, started_at), NOW()) AS minutes_stuck
FROM import_jobs
WHERE status = 'processing'
  AND COALESCE(heartbeat_at, started_at) < (NOW() - INTERVAL 30 MINUTE);
```

**Failure-rate alert (failed rows / total rows > 20% in the last hour):**
```sql
SELECT SUM(failed_rows) AS failed,
       SUM(total_rows)  AS total,
       ROUND(100 * SUM(failed_rows) / NULLIF(SUM(total_rows), 0), 1) AS failure_pct
FROM import_jobs
WHERE created_at >= (NOW() - INTERVAL 1 HOUR)
HAVING failure_pct > 20;
```
A row returned ⇒ page the team (e.g. a scheduled job that runs this and posts to Slack/PagerDuty).

## Assumptions

- **A real queue worker runs.** Imports are async by design; with `QUEUE_CONNECTION=sync` an upload
  would process inline and defeat the purpose. Local dev needs `php artisan queue:work` +
  `schedule:work` (prod: the existing Monica queue/cron containers or Horizon).
- **Contacts land in a vault**, so `vault_id` is required and editor permission is enforced against
  the resolved vault (multi-tenant scoping by `account_id`).
- **Uploads fit in memory for the initial count / parse.** Capped at `IMPORT_MAX_FILE_SIZE_KB`
  (default 20 MB); the orchestrator parses once and hands row payloads to batch jobs.
- **UUID primary keys**, Sanctum auth, and the domain-service (`BaseService`) conventions already
  used across Monica.
- **"Same file" = same bytes.** Idempotency is content-hash based, so a rename is still a duplicate
  and an edited file is not.

## Trade-offs at a glance

| Decision | Chosen | Gave up |
|----------|--------|---------|
| Progress store | Database row on `import_jobs` ([ADR-1](#adr-1--progress-tracking-in-the-database-not-redis)) | Sub-ms Redis counters; accepted because reads are already <50 ms and durability/queryability win |
| Raw file | On disk (local/S3), path in DB ([ADR-2](#adr-2--store-the-raw-file-on-disk-not-in-the-database)) | Simpler single-store if kept in DB; rejected — bloats rows, hurts replication |
| Parse | Once in orchestrator, ship row payloads ([ADR-3](#adr-3--parse-once-in-the-orchestrator-vs-stream-per-batch)) | Re-streaming per batch (lower memory) — but re-reads the file repeatedly |
| Per-row errors | Child `import_job_errors` table ([ADR-4](#adr-4--per-row-errors-in-a-child-table-not-only-a-json-column)) | JSON-only column — can't paginate/stream large failure sets |
| Batch size | 50 rows/job ([ADR-5](#adr-5--batch-size--50)) | Fewer/larger jobs (less overhead) vs more/smaller (finer cancellation) — 50 balances both |
| Idempotency | Content SHA-256 ([ADR-6](#adr-6--idempotency-via-content-hash)) | Cheaper filename+size key — but rename-fragile and collision-prone |

## Running the tests

The test suite uses the `testing` connection (SQLite by default). Prepare it once, then run:

```bash
# one-time: create & migrate the test database
touch database/database-test.sqlite
DB_CONNECTION=testing php artisan migrate --force

# run just the import suite (20 tests)
php artisan test tests/Unit/Domains/Contact/Import
# or, if the full suite hits the default memory_limit:
php -d memory_limit=-1 vendor/bin/phpunit tests/Unit/Domains/Contact/Import

# the project's full pipeline (migrate:fresh + seed + phpunit + phpstan + psalm)
composer run-script test
```

Coverage: upload/initiation & the fast status endpoint, batch processing with per-row error
isolation, cancellation mid-run, error-CSV reconstruction, idempotency/duplicate detection, and
stuck-import recovery. Jobs run on `QUEUE_CONNECTION=sync` (or via `Bus::fake()` where we only assert
dispatch). To exercise it for real, set a database/redis queue and run the three processes in
[Quick start](#running-it-three-processes), then use the `curl` snippets above.

## File map

```
config/import.php                                          # feature flag + tunables
database/migrations/*_create_import_jobs_table.php
database/migrations/*_create_import_job_errors_table.php
app/Models/ImportJob.php
app/Models/ImportJobError.php
app/Domains/Contact/Import/
  ImportRow.php                                            # row DTO
  Parsers/{ContactImportParser, CsvContactParser, VCardContactParser, ParserFactory}.php
  Services/ImportContactRow.php                            # row → Contact (+email/phone)
  Jobs/{ProcessContactImport, ProcessImportBatch}.php      # orchestrator + batch worker
  Exceptions/ImportRowException.php
  Console/RecoverStuckImports.php                          # imports:recover-stuck
  Api/Controllers/ImportController.php
  Api/Requests/StoreImportRequest.php
  Api/Resources/{ImportJobResource, ImportJobErrorResource}.php
routes/api.php                                             # guarded route block
routes/console.php                                         # schedule recovery every 5 min
```

## Architecture Decision Records

Short ADRs for the significant decisions — context, the decision, and what it trades away.

### ADR-1 — Progress tracking in the database, not Redis

**Context.** Clients poll for `processed_rows / failed_rows / total_rows / status`; we must decide
where those counters live.

**Decision.** Store them as columns on the `import_jobs` row and update them with **atomic SQL
increments** (`->increment()`). `GET /api/import/:id` reads only that one row.

**Trade-off.** Redis counters would be sub-millisecond, but a single indexed PK read is already
**<50 ms**, so Redis optimises a path that isn't the bottleneck while adding a second, volatile source
of truth to reconcile after a crash. A durable row is queryable for the list view and for alerting
(`SUM(failed_rows)…`) and survives worker restarts for recovery. Cost: a few small `UPDATE`s per
batch (one write per ~50 rows), which the DB handles easily. Revisit only at thousands of imports/sec.
Atomic increments (not read-modify-write) are what make concurrent batches safe.

### ADR-2 — Store the raw file on disk, not in the database

**Context.** The uploaded file must persist between the request (which returns in <500 ms) and the
orchestrator job that parses it later.

**Decision.** Write the upload to the configured filesystem disk (`IMPORT_DISK`: `local` in dev, `s3`
in prod) and keep only `file_disk` + `file_path` on the `import_jobs` row.

**Trade-off.** A single store (blob in the DB) is simpler to reason about and clean up transactionally,
but multi-MB blobs bloat the row, slow replication/backups, and stream poorly. Disk storage keeps rows
small and lets prod use durable object storage; the cost is a second cleanup concern (orphaned files)
and a disk dependency at parse time, both acceptable and standard for Laravel.

### ADR-3 — Parse once in the orchestrator vs stream per batch

**Context.** Each batch job needs its rows. It could either re-open and stream the file itself, or
receive its rows pre-parsed from the orchestrator.

**Decision.** The orchestrator (`ProcessContactImport`) parses the file **once**, chunks the rows, and
passes each chunk as the batch job's payload. Batch jobs never touch the file.

**Trade-off.** Streaming per batch uses less memory in the orchestrator and keeps payloads tiny, but
re-reads/re-parses the (possibly remote) file M times and forces the raw file to outlive every batch.
Parsing once means the file can be deleted earlier, parsing logic lives in one place, and batch jobs
are pure CPU over their rows — at the cost of holding the chunked rows in the serialized job payloads.
For files within the 20 MB cap this is comfortably the better trade.

### ADR-4 — Per-row errors in a child table, not only a JSON column

**Context.** A large import can produce thousands of row failures that users need to browse and
download.

**Decision.** Persist each failure as a row in `import_job_errors` (with `row_number`, `message`, and
the original `raw` data). Keep a small JSON *sample* (default 20) on `import_jobs.errors` purely for
the fast detail endpoint.

**Trade-off.** A JSON-only column is simpler and atomic with the job row, but it can't be paginated or
streamed and grows unbounded on a hot row. A child table lets `GET /api/import/:id/errors` paginate and
`errors.csv` stream straight from the DB, and — because `raw` holds the original row — the error CSV is
rebuilt without re-reading the upload. Cost: one extra table and insert per failed row.

### ADR-5 — Batch size = 50

**Context.** The orchestrator chunks N rows per `ProcessImportBatch`. N trades queue/DB overhead
against cancellation latency, retry blast-radius, and per-job memory.

**Decision.** Default to **50 rows per job**, configurable via `IMPORT_BATCH_SIZE`.

**Trade-off.** Large chunks (e.g. 1,000) amortise overhead but make a retry re-do up to 1,000 rows,
delay cancellation to every 1,000 rows, and raise per-job memory. Size 1 gives instant cancellation
but one job + heartbeat write per row, so overhead dominates. ~50 amortises overhead over real work,
bounds a cancel/retry to ≤50 rows, and heartbeats often enough for quick stuck-detection. A 10k file
becomes ~200 jobs — parallel across workers without flooding the queue. It's configurable because the
sweet spot depends on row cost and worker count.

### ADR-6 — Idempotency via content hash

**Context.** Users double-click "upload" or retry on a flaky connection; we must not import the same
contacts twice.

**Decision.** Compute **SHA-256 of the file content** on upload. If a *non-failed* import for the same
`(account_id, vault_id, file_hash)` exists within `IMPORT_DUPLICATE_WINDOW_MINUTES` (default 24h),
reject with **409** and point at the existing job. Configurable / disable-able.

**Trade-off.** Keying on filename + size + timestamp is cheaper but rename-fragile and collision-prone;
content hashing is rename-proof and collision-resistant, at the cost of hashing the bytes once on
upload (negligible) and treating a legitimately re-edited file as new only once its bytes differ —
which is the desired behaviour.
