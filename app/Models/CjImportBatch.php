<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class CjImportBatch extends Model
{
    public const MODE_SKIP = 'skip';

    public const MODE_UPDATE_PRESERVE = 'update_preserve_prices';

    public const ACTIVE_STATUSES = ['queued', 'discovering', 'processing'];

    protected $fillable = [
        'user_id',
        'status',
        'keyword',
        'markup_percent',
        'duplicate_mode',
        'max_items',
        'total_products',
        'processed_count',
        'imported_count',
        'updated_count',
        'skipped_count',
        'failed_count',
        'current_product_pid',
        'error_message',
        'failed_items',
        'started_at',
        'finished_at',
    ];

    protected $casts = [
        'markup_percent'  => 'float',
        'max_items'       => 'integer',
        'total_products'  => 'integer',
        'processed_count' => 'integer',
        'imported_count'  => 'integer',
        'updated_count'   => 'integer',
        'skipped_count'   => 'integer',
        'failed_count'    => 'integer',
        'failed_items'    => 'array',
        'started_at'      => 'datetime',
        'finished_at'     => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE_STATUSES, true);
    }

    public function isCancelled(): bool
    {
        return $this->status === 'cancelled';
    }

    public function progressPercent(): int
    {
        if ($this->status === 'completed') {
            return 100;
        }

        if ($this->total_products <= 0) {
            return 0;
        }

        return min(100, (int) round(($this->processed_count / $this->total_products) * 100));
    }

    public function recordItemOutcome(string $outcome, ?string $pid = null, ?string $error = null): void
    {
        DB::transaction(function () use ($outcome, $pid, $error): void {
            /** @var self|null $locked */
            $locked = self::query()->lockForUpdate()->find($this->id);
            if (! $locked) {
                return;
            }

            $locked->processed_count++;

            match ($outcome) {
                'imported' => $locked->imported_count++,
                'updated'  => $locked->updated_count++,
                'skipped'  => $locked->skipped_count++,
                default    => $locked->failed_count++,
            };

            if ($outcome === 'failed' && filled($error)) {
                $items = is_array($locked->failed_items) ? $locked->failed_items : [];
                if (count($items) < 50) {
                    $items[] = [
                        'pid'   => $pid,
                        'error' => mb_substr($error, 0, 500),
                    ];
                    $locked->failed_items = $items;
                }
            }

            if ($locked->status === 'processing' && $locked->total_products > 0 && $locked->processed_count >= $locked->total_products) {
                $locked->status = 'completed';
                $locked->current_product_pid = null;
                $locked->finished_at = now();
            }

            $locked->save();
            $this->setRawAttributes($locked->getAttributes(), true);
        });
    }
}
