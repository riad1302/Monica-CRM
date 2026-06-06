<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A single failed row within an import, with its original data preserved so the
 * downloadable error CSV can be rebuilt without re-reading the upload.
 *
 * @property int $id
 * @property string $import_job_id
 * @property int $row_number
 * @property array<string,mixed>|null $raw
 * @property string $message
 */
class ImportJobError extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'import_job_id',
        'row_number',
        'raw',
        'message',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'raw' => 'array',
        'row_number' => 'integer',
    ];

    public function importJob(): BelongsTo
    {
        return $this->belongsTo(ImportJob::class);
    }
}
