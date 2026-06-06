<?php

namespace App\Domains\Contact\Import\Jobs;

use App\Domains\Contact\Import\Parsers\ParserFactory;
use App\Models\ImportJob;
use Illuminate\Bus\Batch;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Orchestrator job: reads the uploaded file once, splits it into chunks, and
 * dispatches a Bus batch of {@see ProcessImportBatch} jobs. Keeping the parse in
 * one place means batch jobs never re-read the file (see ADR-3).
 */
class ProcessContactImport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public string $importJobId) {}

    public function handle(): void
    {
        $job = ImportJob::find($this->importJobId);

        if ($job === null || $job->status !== ImportJob::STATUS_PENDING) {
            return; // already started, cancelled, or gone
        }

        try {
            $contents = Storage::disk($job->file_disk)->get($job->file_path);
            if ($contents === null) {
                throw new \RuntimeException('Uploaded file could not be read.');
            }

            $parser = ParserFactory::for($job->format);
            $batchSize = max(1, (int) config('import.batch_size', 50));

            $chunks = [];
            $current = [];
            $total = 0;
            foreach ($parser->rows($contents) as $row) {
                $current[] = $row;
                $total++;
                if (count($current) >= $batchSize) {
                    $chunks[] = $current;
                    $current = [];
                }
            }
            if ($current !== []) {
                $chunks[] = $current;
            }

            $job->update([
                'total_rows' => $total,
                'status' => ImportJob::STATUS_PROCESSING,
                'started_at' => now(),
                'heartbeat_at' => now(),
            ]);

            if ($total === 0) {
                $job->update(['status' => ImportJob::STATUS_COMPLETED, 'completed_at' => now()]);

                return;
            }

            $importJobId = $job->id;
            $batchJobs = array_map(
                fn (array $rows): ProcessImportBatch => new ProcessImportBatch($importJobId, $rows),
                $chunks
            );

            // Batch callbacks are serialized into the job_batches table, so they must
            // not capture $this (a bound closure drags the job/worker graph into the
            // SerializableClosure and crashes on unserialize). Use static closures.
            $batch = Bus::batch($batchJobs)
                ->name("contact-import:{$importJobId}")
                ->allowFailures(false) // a crashed batch cancels the rest
                ->then(static fn (Batch $b) => self::markCompleted($importJobId))
                ->catch(static fn (Batch $b, Throwable $e) => self::markFailed($importJobId, $e->getMessage()))
                ->finally(static fn (Batch $b) => self::stampFinished($importJobId))
                ->dispatch();

            $job->update(['batch_id' => $batch->id]);
        } catch (Throwable $e) {
            $this->markFailed($job->id, $e->getMessage());
        }
    }

    public function failed(Throwable $exception): void
    {
        self::markFailed($this->importJobId, $exception->getMessage());
    }

    private static function markCompleted(string $importJobId): void
    {
        $job = ImportJob::find($importJobId);
        if ($job === null || $job->isFinished()) {
            return;
        }

        // Every row failing means the import as a whole failed.
        $status = ($job->total_rows > 0 && $job->failed_rows >= $job->total_rows)
            ? ImportJob::STATUS_FAILED
            : ImportJob::STATUS_COMPLETED;

        $job->update(['status' => $status, 'completed_at' => now()]);
    }

    private static function markFailed(string $importJobId, string $message): void
    {
        $job = ImportJob::find($importJobId);
        if ($job === null || $job->isFinished()) {
            return;
        }

        $job->update([
            'status' => ImportJob::STATUS_FAILED,
            'error_message' => $message,
            'completed_at' => now(),
        ]);
    }

    private static function stampFinished(string $importJobId): void
    {
        ImportJob::where('id', $importJobId)
            ->whereNull('completed_at')
            ->update(['completed_at' => now()]);
    }
}
