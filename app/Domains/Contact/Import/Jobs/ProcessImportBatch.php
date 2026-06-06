<?php

namespace App\Domains\Contact\Import\Jobs;

use App\Domains\Contact\Import\Exceptions\ImportRowException;
use App\Domains\Contact\Import\ImportRow;
use App\Domains\Contact\Import\Services\ImportContactRow;
use App\Models\ImportJob;
use App\Models\ImportJobError;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

use function Safe\json_encode;

/**
 * Processes one chunk of rows. Per-row failures are isolated (caught, recorded,
 * and skipped) so one bad row never fails the chunk. A *thrown* exception means
 * an infrastructure problem and fails the whole import via the Bus batch.
 */
class ProcessImportBatch implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 10;

    /**
     * @param  array<int,ImportRow>  $rows
     */
    public function __construct(
        public string $importJobId,
        public array $rows,
    ) {}

    public function handle(): void
    {
        if ($this->batch()?->cancelled()) {
            return;
        }

        $job = ImportJob::find($this->importJobId);
        if ($job === null || $job->status !== ImportJob::STATUS_PROCESSING) {
            return; // cancelled, failed, or gone
        }

        $importer = new ImportContactRow;
        $processed = 0;
        $failed = 0;
        $errorRows = [];

        foreach ($this->rows as $row) {
            // Stop promptly if the user cancelled while this chunk was running.
            if ($this->batch()?->cancelled()) {
                break;
            }

            $processed++;

            try {
                $importer->execute($job, $row);
            } catch (ImportRowException $e) {
                $failed++;
                $errorRows[] = $this->errorPayload($row, $e->getMessage());
            }
        }

        $this->flush($job->id, $processed, $failed, $errorRows);
    }

    /**
     * Atomically persist this chunk's progress and errors.
     *
     * @param  array<int,array<string,mixed>>  $errorRows
     */
    private function flush(string $importJobId, int $processed, int $failed, array $errorRows): void
    {
        if ($errorRows !== []) {
            ImportJobError::insert($errorRows);
        }

        DB::table('import_jobs')
            ->where('id', $importJobId)
            ->update([
                'processed_rows' => DB::raw('processed_rows + '.(int) $processed),
                'failed_rows' => DB::raw('failed_rows + '.(int) $failed),
                'heartbeat_at' => now(),
                'updated_at' => now(),
            ]);

        if ($errorRows !== []) {
            $this->refreshErrorSample($importJobId);
        }
    }

    /**
     * Keep a small sample of the most recent errors inline for the fast detail endpoint.
     */
    private function refreshErrorSample(string $importJobId): void
    {
        $sampleSize = max(0, (int) config('import.error_sample_size', 20));

        $sample = ImportJobError::where('import_job_id', $importJobId)
            ->orderByDesc('row_number')
            ->limit($sampleSize)
            ->get(['row_number', 'message'])
            ->map(fn (ImportJobError $e): array => ['row' => $e->row_number, 'message' => $e->message])
            ->sortBy('row')
            ->values()
            ->all();

        DB::table('import_jobs')->where('id', $importJobId)->update([
            'errors' => json_encode($sample),
        ]);
    }

    /**
     * @return array<string,mixed>
     */
    private function errorPayload(ImportRow $row, string $message): array
    {
        return [
            'import_job_id' => $this->importJobId,
            'row_number' => $row->number,
            'raw' => json_encode($row->data),
            'message' => $message,
            'created_at' => now(),
        ];
    }

    public function failed(Throwable $exception): void
    {
        // The Bus batch ->catch() handler marks the import failed; nothing to do here.
    }
}
