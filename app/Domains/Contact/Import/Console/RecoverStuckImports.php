<?php

namespace App\Domains\Contact\Import\Console;

use App\Models\ImportJob;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Bus;

/**
 * Detects imports stuck in "processing" (a batch crashed and never reported back)
 * and fails them so they stop blocking the queue and surface in alerting.
 */
class RecoverStuckImports extends Command
{
    protected $signature = 'imports:recover-stuck {--dry-run : List stuck imports without changing them}';

    protected $description = 'Fail imports stuck in processing beyond the configured threshold';

    public function handle(): int
    {
        $minutes = max(1, (int) config('import.stuck_after_minutes', 30));
        $threshold = now()->subMinutes($minutes);

        $stuck = ImportJob::where('status', ImportJob::STATUS_PROCESSING)
            ->where(function ($q) use ($threshold) {
                $q->where('heartbeat_at', '<', $threshold)
                    ->orWhere(fn ($q2) => $q2->whereNull('heartbeat_at')->where('started_at', '<', $threshold));
            })
            ->get();

        if ($stuck->isEmpty()) {
            $this->info('No stuck imports found.');

            return self::SUCCESS;
        }

        foreach ($stuck as $import) {
            $this->warn("Stuck import {$import->id} ({$import->filename}): {$import->processed_rows}/{$import->total_rows}");

            if ($this->option('dry-run')) {
                continue;
            }

            // Cancel any lingering batch so queued jobs don't resume later.
            if ($import->batch_id !== null) {
                Bus::findBatch($import->batch_id)?->cancel();
            }

            $import->update([
                'status' => ImportJob::STATUS_FAILED,
                'error_message' => "Import marked as failed: no progress for over {$minutes} minutes.",
                'completed_at' => now(),
            ]);
        }

        $this->info($this->option('dry-run')
            ? "{$stuck->count()} stuck import(s) would be failed."
            : "Recovered {$stuck->count()} stuck import(s).");

        return self::SUCCESS;
    }
}
