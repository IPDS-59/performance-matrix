<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;

/**
 * One problem (kendala) of a team in one month, with what was done and what follows. Feeds the quarter's analysis, and,
 * when it names an RK, that RK's row of the monthly recap.
 */
class TeamIssue extends Model
{
    use HasFactory;

    public const STATUSES = ['open', 'in_progress', 'done'];

    protected $fillable = ['team_id', 'performance_plan_id', 'year', 'month', 'issue', 'solution', 'follow_up', 'pic', 'deadline', 'status', 'evidence_url', 'created_by'];

    protected $casts = ['year' => 'integer', 'month' => 'integer', 'deadline' => 'date'];

    private static ?bool $linksRk = null;

    /**
     * Whether the RK link exists yet. A release is unpacked before its migration runs, so until then the pages work as
     * before instead of failing on the missing column.
     */
    public static function linksRk(): bool
    {
        return self::$linksRk ??= Schema::hasColumn('team_issues', 'performance_plan_id');
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /** The RK this kendala belongs to; null for a team-wide kendala. */
    public function performancePlan(): BelongsTo
    {
        return $this->belongsTo(PerformancePlan::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'created_by');
    }
}
