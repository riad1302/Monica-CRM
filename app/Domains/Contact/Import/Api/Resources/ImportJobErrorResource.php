<?php

namespace App\Domains\Contact\Import\Api\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Models\ImportJobError
 */
class ImportJobErrorResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'row' => $this->row_number,
            'message' => $this->message,
        ];
    }
}
