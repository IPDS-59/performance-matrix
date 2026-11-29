<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One problem (kendala) of a team in one month, with what was done and what follows. Feeds the quarter's analysis. */
class TeamIssue extends Model
{
    use HasFactory;

    public const STATUSES = ['open', 'in_progress', 'done'];

    protected $fillable = ['team_id', 'year', 'month', 'issue', 'solution', 'follow_up', 'pic', 'deadline', 'status', 'evidence_url', 'created_by'];

    protected $casts = ['year' => 'integer', 'month' => 'integer', 'deadline' => 'date'];

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'created_by');
    }
}
