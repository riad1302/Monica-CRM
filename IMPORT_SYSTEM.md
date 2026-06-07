# Reliable Background Import System — Monica CRM

> Envobyte Senior Backend Assignment — branch `envobyte-assignment`.
> This document is both the **plan** and the **deliverable README** (approach, assumptions,
> trade-offs, ADRs, monitoring, and test instructions).

---

## 0. Quick start — running the project & this feature

### 0.1 Requirements

| Tool | Version | Notes |
|------|---------|-------|
| PHP | `^8.3` | see `composer.json` |
| Composer | 2.x | PHP deps |
| Node + Yarn | Node 18+ | front-end assets |
| Database | MySQL 8 / MariaDB / SQLite | SQLite is fine for local + tests |
| Queue driver | database / redis | **required** — imports run on the queue |

### 0.2 First-time setup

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

### 0.3 Running it (three processes)

The import system is **asynchronous**, so a queue worker and the scheduler must be running
alongside the web server — otherwise uploads stay `pending` forever.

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

### 0.4 Smoke-test an import end to end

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

---

## 0.5 What changed in this assignment (changeset summary)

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
| **Tests** | `tests/Unit/Domains/Contact/Import/**` (19 passing) |

A full file map is in [§12](#12-file-map).

---

## 0.6 How an import job is handled (lifecycle)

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

Details for each step are expanded in [§2](#2-target-architecture)–[§6](#6-concurrency--idempotency).

---

## 1. Problem analysis — the current import flow

Monica today has **no CSV import and no user-facing "import contacts" page**. The only import path
is **CardDAV/vCard**, and it works like this:

| Step | File | Behaviour |
|------|------|-----------|
| A CardDAV client `PUT`s a vCard | `app/Domains/Contact/Dav/...` | One HTTP request = one card |
| vCard string is parsed | `app/Domains/Contact/Dav/Services/ReadVObject.php` | Sabre VObject |
| Card routed to importers | `app/Domains/Contact/Dav/Services/ImportVCard.php` | `ImportVCardResource` subclasses (`ImportContact`, `ImportContactInformation`, `ImportAddress`, …) |
| Contact persisted | `ImportVCard::processEntryCard()` | Synchronous, inside the request |

**Issues with using this as a bulk importer (some not mentioned in the brief):**

1. **Synchronous & per-request.** `ImportVCard::execute()` runs inside the HTTP request. A
   500-row file means 500 sequential DB-heavy operations → request timeout well before completion.
2. **No progress, no persistence of state.** The caller gets a spinner. There is no record of
   "how many done / how many failed / is it still running".
3. **No batching / memory ceiling.** A large file is held and processed in one pass.
4. **Error handling is all-or-nothing per card** and errors are returned inline, never stored, so
   they cannot be reviewed or downloaded later.
5. **No idempotency / no recovery.** Re-uploading the same file silently duplicates work; a crash
   mid-import leaves no way to detect or resume.
6. **`ImportVCard` caches importers in a `static` property** (`self::$importers`) — fine per request,
   a subtle foot-gun across many jobs in one worker process (state leaks between tenants if not reset).

So this assignment is effectively **greenfield**: we build a new, observable, queued import pipeline
and **reuse the existing per-field creation services** (`CreateContact`, contact-information creation,
and the existing `ImportVCard` service for vCard files) so we don't duplicate domain logic.

---

## 2. Target architecture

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
  discussed in [ADR-3](#adr-3--parse-once-in-orchestrator-vs-stream-per-batch).
- **Laravel Bus Batches** give us cancellation, `then/catch/finally`, and progress primitives for
  free, and `queue:prune-batches` already runs in Monica's scheduler.
- **Error isolation lives in the batch job** (per-row `try/catch`), so a bad row never fails the
  batch. A *thrown* exception means an infrastructure crash → the batch fails → remaining batches are
  cancelled → import marked `failed`.
- **Everything is behind a feature flag** (`config('import.enabled')`) and isolated in
  `app/Domains/Contact/Import/` + `app/Http/.../Import` so it is trivial to remove.

---

## 3. Database schema

### `import_jobs`

| Column | Type | Purpose |
|--------|------|---------|
| `id` | uuid (pk) | Matches Monica's UUID convention |
| `account_id` | uuid (fk) | Scoping / sharding |
| `user_id` | uuid (fk) | Who initiated |
| `vault_id` | uuid (fk) | **Added** — contacts must land in a vault; needed for permission checks |
| `filename` | string | Original uploaded name (for display) |
| `format` | enum(`csv`,`vcard`) | **Added** — selects the parser/importer |
| `file_disk` / `file_path` | string | **Added** — where the raw upload lives (local/S3); not stored in DB. See [ADR-2](#adr-2--store-the-raw-file-on-disk-not-in-the-database) |
| `file_hash` | string(64), indexed | **Added** — SHA-256 for duplicate detection ([§6](#6-concurrency--idempotency)) |
| `total_rows` | unsigned int | Count after parsing |
| `processed_rows` | unsigned int | Incremented atomically by batch jobs |
| `failed_rows` | unsigned int | Incremented atomically by batch jobs |
| `status` | enum | `pending · processing · completed · failed · cancelled` (**added** `cancelled`) |
| `errors` | json | **Sample** of the most recent N row errors, for the fast detail endpoint |
| `error_message` | string null | **Added** — fatal/infrastructure error (parse failure, crash) |
| `batch_id` | string null | **Added** — Laravel `job_batches.id`, for cancellation & recovery |
| `started_at` | timestamp null | When processing began |
| `completed_at` | timestamp null | When it finished (any terminal state) |
| `heartbeat_at` | timestamp null | **Added** — last time a batch made progress; drives stuck detection |
| `cancelled_at` | timestamp null | **Added** — when a cancel was requested |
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

---

## 4. API

All routes are under `auth:sanctum`, ability-guarded (`read`/`write`), and behind the feature flag.

| Method | Path | Notes |
|--------|------|-------|
| `POST` | `/api/import` | `multipart/form-data`: `file`, `vault_id`, optional `format`. Validates, stores, counts, creates `ImportJob(pending)`, dispatches. **201**, returns the job. Target **<500ms**. |
| `GET` | `/api/import` | Paginated list for the user (`page`, `limit`). Reads only `import_jobs`. |
| `GET` | `/api/import/:id` | Detailed status + `progress_pct`, `estimated_remaining_sec`, recent `errors`. Reads **only** the `import_jobs` row → **<50ms**. |
| `POST` | `/api/import/:id/cancel` | Sets `cancelled`, cancels the Bus batch; running batch exits at the next row, no new batches start. |
| `GET` | `/api/import/:id/errors` | Paginated per-row errors (`row`, `message`). |
| `GET` | `/api/import/:id/errors.csv` | Streamed CSV: original columns **+ `error`** column. |

Response shapes match the brief's samples (see `ImportJobResource`).

---

## 5. Batch processing & error isolation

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

---

## 6. Concurrency & idempotency

- **Duplicate uploads.** On upload we compute **SHA-256 of the file content**. If a *non-failed*
  import for the same `(account_id, vault_id, file_hash)` exists within
  `config('import.duplicate_window_minutes')` (default 1440 / 24h), we **reject with 409** and point
  at the existing job. Configurable / disable-able. Chosen over filename+size+date because content
  hashing is collision-resistant and rename-proof. (Discussed in [ADR-6](#adr-6--idempotency-via-content-hash).)
- **Crashed batch (stuck `processing`).** Each batch updates `heartbeat_at`. The scheduled command
  `imports:recover-stuck` finds imports `processing` with `heartbeat_at` older than
  `config('import.stuck_after_minutes')` (default 30) and whose Bus batch is finished/gone, and marks
  them `failed` with a clear `error_message`. Bus-batch job retries (`tries`/`backoff`) handle
  transient batch failures before that.
- **Cancel while running.** `cancel` sets `status=cancelled`, `cancelled_at`, and calls
  `$batch->cancel()`. `ProcessImportBatch` checks `batch()->cancelled()` **and** re-reads the import
  status at the top of the loop, so the in-flight batch stops at the next row and no queued batch
  does any work.

---

## 7. Observability & alerting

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

---

## 8. Architecture Decision Records

### ADR-1 — Database for progress tracking (vs Redis)
**Decision:** store progress in `import_jobs` (MySQL). **Why:** progress must survive worker
restarts, be queryable for the list/recovery/alerting SQL, and be transactional with status changes.
The detail endpoint reads a single indexed row (<50ms), so DB load is negligible. Redis would add a
second source of truth and a sync problem. **Cost:** counter writes hit the DB; mitigated by atomic
`increment()` once per *batch* (not per row) where possible and per-row only for the failure counter.

### ADR-2 — Store the raw file on disk, not in the database
**Decision:** keep the upload on the configured filesystem disk (`local` in dev, S3 in prod) and only
store `file_disk`/`file_path`. **Why:** a 50k-row CSV is megabytes; BLOBs bloat the table, backups,
and replication. Disk/S3 is the right tier. The brief explicitly invites this question.

### ADR-3 — Parse once in orchestrator vs stream per batch
**Decision:** the orchestrator parses the file once and ships row payloads into batch jobs.
**Why:** avoids N re-reads of a large file and lets us delete the upload sooner. **Trade-off:** the
orchestrator must read the file once into chunks (bounded memory via a generator + `array_chunk` of
50). For *very* large files (10×), the alternative is storing parsed rows in a staging table and
having batches read row-ranges — noted as the scale-out path below.

### ADR-4 — Per-row errors in a child table, not only a JSON column
**Decision:** `import_job_errors` table + a small JSON *sample* on `import_jobs`. **Why:** errors must
be **paginated** and **downloadable with original row data**; an unbounded JSON column can't be paged,
indexed, or appended concurrently without read-modify-write races. The JSON sample keeps the hot
detail endpoint single-row and fast.

### ADR-5 — Batch size = 50
**Decision:** default 50 rows/batch, configurable. **Why:** balances per-job overhead (too small =
queue churn, too many `job_batches` rows) against memory and blast radius (too large = more work lost
on a crash, longer to react to cancel). 50 keeps each job well under typical memory limits and gives
progress granularity of ~10% on a 500-row file. Tunable via `IMPORT_BATCH_SIZE`.

### ADR-6 — Idempotency via content hash
**Decision:** SHA-256 of file content within a time window. **Why:** rename-proof and
collision-resistant vs filename+size+date. Windowed + disable-able so legitimate re-imports are still
possible. Returns 409 with the existing job rather than silently dropping or duplicating.

---

## 9. Production awareness

- **10× scale (millions of contacts, huge files):** move parsed rows to a **staging table** and have
  batches read row-ranges (removes the orchestrator's single-read), shard the import queue per
  account, and cap concurrent imports per account. The interfaces (`ContactImportParser`,
  `ImportContactRow`) make this swap local.
- **Rollback:** flip `IMPORT_ENABLED=false` — routes 404, no jobs dispatch. The two migrations are
  additive and reversible (`down()` drops the tables); no existing schema is touched.
- **Debugging a stuck import:** `GET /api/import/:id` → check `heartbeat_at`; inspect `job_batches`
  by `batch_id`; `php artisan imports:recover-stuck --dry-run` lists candidates; failed batch jobs are
  in `failed_jobs`.
- **Easy to remove:** all code lives under `app/Domains/Contact/Import/`, the HTTP layer under
  `App\Domains\Contact\Import\Api`, two migrations, one config file, and a guarded route block.

---

## 10. Assumptions

- The import targets a **vault**, so `vault_id` is required on upload and the user must be a vault
  editor (reusing Monica's existing permission services).
- CSV header is **`name,email,phone`** (and tolerant of `first_name`/`last_name`); a `name` is the
  minimum required field. vCard files reuse Monica's existing `ImportVCard` service per card.
- "Row" = one contact (one CSV data row / one `VCARD`).
- Estimated-remaining is a simple linear projection from elapsed time and processed ratio.

---

## 11. Running the tests

The test suite uses the `testing` connection (SQLite by default). Prepare it once, then run:

```bash
# one-time: create & migrate the test database
touch database/database-test.sqlite
DB_CONNECTION=testing php artisan migrate --force

# run just the import suite
php artisan test --filter=Import

# the project's full pipeline (migrate:fresh + seed + phpunit + phpstan + psalm)
composer run-script test
```

> Note: running the whole suite in a single PHP process can exceed a 128 MB `memory_limit`.
> The project runs it under paratest/CI with a higher limit; to run just this feature directly:
> `php -d memory_limit=-1 vendor/bin/phpunit tests/Unit/Domains/Contact/Import` → **19 passing**.

Tests cover: upload/initiation & status, batch processing with per-row error isolation,
cancellation, error-CSV generation, idempotency/duplicate detection, the fast progress endpoint,
and stuck-import recovery. Jobs run synchronously in tests (`QUEUE_CONNECTION=sync`) and via
`Bus::fake()` where we only assert dispatch.

---

## 12. File map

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
routes/console.php                                         # schedule recovery hourly
```
