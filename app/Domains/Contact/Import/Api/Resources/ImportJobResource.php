<?php

namespace App\Domains\Contact\Import\Api\Resources;

use App\Helpers\DateHelper;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Models\ImportJob
 */
class ImportJobResource extends JsonResource
{
    private bool $detailed = false;

    /**
     * Include the heavier, detail-only fields (errors sample, ETA, started_at).
     */
    public function detailed(bool $detailed = true): static
    {
        $this->detailed = $detailed;

        return $this;
    }

    public function toArray($request): array
    {
        $data = [
            'id' => $this->id,
            'filename' => $this->filename,
            'total_rows' => $this->total_rows,
            'processed_rows' => $this->processed_rows,
            'failed_rows' => $this->failed_rows,
            'status' => $this->status,
            'progress_pct' => $this->progressPct(),
            'created_at' => DateHelper::getTimestamp($this->created_at),
        ];

        if ($this->detailed) {
            $data['errors'] = collect($this->errors ?? [])
                ->map(fn ($e): array => ['row' => $e['row'] ?? null, 'message' => $e['message'] ?? null])
                ->all();
            $data['started_at'] = $this->started_at !== null ? DateHelper::getTimestamp($this->started_at) : null;
            $data['completed_at'] = $this->completed_at !== null ? DateHelper::getTimestamp($this->completed_at) : null;
            $data['estimated_remaining_sec'] = $this->estimatedRemainingSeconds();
        }

        return $data;
    }
}
