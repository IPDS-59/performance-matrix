<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;

/**
 * One paraphrase entry of the PJ for an RK in one week or month of a team, with its own target, satuan and capaian.
 * An RK may hold several entries (position 1, 2, …). The members' own numbers stay on their plan items.
 */
class RkRecap extends Model
{
    protected $fillable = [
        'team_id', 'performance_plan_id', 'period_type', 'period_start', 'position',
        'paraphrase', 'target', 'target_unit', 'capaian',
        'locked_at', 'locked_by', 'created_by',
    ];

    protected $casts = [
        'period_start' => 'date:Y-m-d',
        'position' => 'integer',
        'target' => 'decimal:2',
        'capaian' => 'decimal:2',
        'locked_at' => 'datetime',
    ];

    private static ?bool $hasPositions = null;

    /**
     * Whether entries exist yet. A release is unpacked before its migration runs, so until then an RK keeps one
     * paraphrase, as before, instead of failing on the missing column.
     */
    public static function hasPositions(): bool
    {
        return self::$hasPositions ??= Schema::hasColumn('rk_recaps', 'position');
    }

    /** The percent of one entry: capaian over target (an empty capaian counts as 0); null without a target. */
    public static function percent(mixed $target, mixed $capaian): ?float
    {
        return $target !== null && (float) $target > 0 ? round((float) ($capaian ?? 0) / (float) $target * 100, 2) : null;
    }

    public function performancePlan(): BelongsTo
    {
        return $this->belongsTo(PerformancePlan::class);
    }

    public function lockedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'locked_by');
    }

    public function isLocked(): bool
    {
        return $this->locked_at !== null;
    }

    public function scopeForPeriod(Builder $query, int $teamId, string $type, string $start): Builder
    {
        return $query->where('team_id', $teamId)->where('period_type', $type)->whereDate('period_start', $start);
    }

    /** Entries in the PJ's order. */
    public function scopeInOrder(Builder $query): Builder
    {
        return self::hasPositions() ? $query->orderBy('position')->orderBy('id') : $query->orderBy('id');
    }
}
