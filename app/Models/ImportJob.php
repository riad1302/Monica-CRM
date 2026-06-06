<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Tracks a single background contact import (CSV or vCard).
 *
 * @property string $id
 * @property string $account_id
 * @property string $user_id
 * @property string $vault_id
 * @property string $filename
 * @property string $format
 * @property string|null $file_disk
 * @property string|null $file_path
 * @property string|null $file_hash
 * @property int $total_rows
 * @property int $processed_rows
 * @property int $failed_rows
 * @property string $status
 * @property array<int,array<string,mixed>>|null $errors
 * @property string|null $error_message
 * @property string|null $batch_id
 * @property \Illuminate\Support\Carbon|null $started_at
 * @property \Illuminate\Support\Carbon|null $completed_at
 * @property \Illuminate\Support\Carbon|null $cancelled_at
 * @property \Illuminate\Support\Carbon|null $heartbeat_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property-read \App\Models\Account $account
 */
class ImportJob extends Model
{
    use HasFactory, HasUuids;

    /** Statuses */
    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

    /** Formats */
    public const FORMAT_CSV = 'csv';

    public const FORMAT_VCARD = 'vcard';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'account_id',
        'user_id',
        'vault_id',
        'filename',
        'format',
        'file_disk',
        'file_path',
        'file_hash',
        'total_rows',
        'processed_rows',
        'failed_rows',
        'status',
        'errors',
        'error_message',
        'batch_id',
        'started_at',
        'completed_at',
        'cancelled_at',
        'heartbeat_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'errors' => 'array',
        'total_rows' => 'integer',
        'processed_rows' => 'integer',
        'failed_rows' => 'integer',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'heartbeat_at' => 'datetime',
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function vault(): BelongsTo
    {
        return $this->belongsTo(Vault::class);
    }

    /**
     * @return HasMany<ImportJobError, $this>
     */
    public function errorRows(): HasMany
    {
        return $this->hasMany(ImportJobError::class);
    }

    /**
     * Progress as an integer percentage (0-100).
     */
    public function progressPct(): int
    {
        if ($this->total_rows <= 0) {
            return $this->isFinished() ? 100 : 0;
        }

        return (int) min(100, floor($this->processed_rows * 100 / $this->total_rows));
    }

    /**
     * Rough linear estimate of the seconds remaining, or null when not applicable.
     */
    public function estimatedRemainingSeconds(): ?int
    {
        if ($this->status !== self::STATUS_PROCESSING || $this->started_at === null || $this->processed_rows <= 0) {
            return null;
        }

        $elapsed = max(1, now()->diffInSeconds($this->started_at, true));
        $rate = $this->processed_rows / $elapsed; // rows per second
        $remaining = max(0, $this->total_rows - $this->processed_rows);

        return $rate > 0 ? (int) ceil($remaining / $rate) : null;
    }

    public function isFinished(): bool
    {
        return in_array($this->status, [
            self::STATUS_COMPLETED,
            self::STATUS_FAILED,
            self::STATUS_CANCELLED,
        ], true);
    }

    public function isCancelled(): bool
    {
        return $this->status === self::STATUS_CANCELLED;
    }
}
