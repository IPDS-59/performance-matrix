<?php

namespace App\Services\Kinetik;

use App\Models\Employee;
use App\Models\PerformancePlan;
use App\Models\PlanItem;
use App\Models\Project;
use App\Models\RecapOverride;
use App\Models\RkRecap;
use App\Models\Team;
use App\Models\TeamIssue;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The team recap, read from the members' plan items and what the PJ wrote in
 * rk_recaps (week, month) or recap_overrides (quarter, FRA). Live queries only,
 * portable across SQLite (local/CI) and Postgres (prod).
 */
class RecapAggregator
{
    /**
     * Week and month: one panel per RK of the team, for the paraphrase box.
     * Entries are the members' own plan items; the PJ cannot edit them here.
     *
     * @return list<array<string, mixed>>
     */
    public function panels(Team $team, string $type, Carbon $start): array
    {
        [$from, $to] = $this->range($type, $start);
        $items = $this->items($team, $type, $from, $to)->groupBy('performance_plan_id');
        $recaps = RkRecap::forPeriod($team->id, $type, $from->toDateString())->inOrder()->get()->groupBy('performance_plan_id');
        $context = $type === 'month' ? $this->weekParaphrases($team, $from, $to) : collect();
        $issues = $type === 'month' ? $this->issues($team, $from->year, [$from->month])->groupBy('performance_plan_id') : collect();

        return $this->teamPlans($team)
            ->map(function (PerformancePlan $plan) use ($items, $recaps, $context, $issues) {
                $planItems = $items->get($plan->id, collect());

                return [
                    'performance_plan_id' => $plan->id,
                    'rk_description' => $plan->description,
                    'project_id' => $plan->project_id,
                    'project_name' => $plan->project?->name,
                    'pic_employee_id' => $plan->pic_employee_id,
                    'entry_count' => $planItems->count(),
                    'entries' => $this->entries($planItems),
                    // The PJ's paraphrase entries, each with its own numbers.
                    'recaps' => self::recapEntries($recaps->get($plan->id, collect())),
                    'default_unit' => $planItems->pluck('target_unit')->filter()->first() ?? $plan->target_unit,
                    'weeks' => $context->get($plan->id, []),
                    // Month: the PJ's kendala of the RK, written in the same form as the paraphrase.
                    'issues' => $issues->get($plan->id, collect())->map(fn (TeamIssue $i) => self::issueFields($i))->values()->all(),
                ];
            })
            // RK with entries or a recap first, then alphabetical.
            ->sortBy(fn (array $panel) => [$panel['entry_count'] === 0 && $panel['recaps'] === [] ? 1 : 0, mb_strtolower($panel['rk_description'])])
            ->values()
            ->all();
    }

    /**
     * Team weekly recap rows, segmented by Projek.
     *
     * @return array<int, array<string, mixed>>
     */
    public function weekly(Team $team, string $weekStart): array
    {
        return $this->segments($team, 'week', Carbon::parse($weekStart)->startOfWeek(Carbon::MONDAY), $this->noOverrides());
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function monthly(Team $team, int $year, int $month): array
    {
        // The kendala the PJ tied to an RK this month go on that RK's row, like the Rapat Bulanan sheet's permasalahan,
        // solusi, RTL and deadline columns. An RK with only a kendala still gets its row.
        $issues = $this->issues($team, $year, [$month])->groupBy('performance_plan_id');
        $segments = $this->segments($team, 'month', Carbon::create($year, $month, 1), $this->noOverrides(), $issues->keys());

        return array_map(fn (array $segment) => [
            ...$segment,
            'rows' => array_map(fn (array $row) => [
                ...$row,
                'issues' => $issues->get($row['performance_plan_id'], collect())->map(fn (TeamIssue $i) => self::issueFields($i))->values()->all(),
            ], $segment['rows']),
        ], $segments);
    }

    /**
     * The kendala the PJ wrote on the team's RK in the given months.
     *
     * @param  list<int>  $months
     * @return Collection<int, TeamIssue>
     */
    private function issues(Team $team, int $year, array $months): Collection
    {
        if (! TeamIssue::linksRk()) {
            return collect();
        }

        return TeamIssue::where('team_id', $team->id)->where('year', $year)->whereIn('month', $months)->whereNotNull('performance_plan_id')
            ->orderBy('month')->orderBy('id')->get();
    }

    /** @return array{issue: string, solution: ?string, follow_up: ?string, deadline: ?string, status: string} */
    private static function issueFields(TeamIssue $i): array
    {
        return ['issue' => $i->issue, 'solution' => $i->solution, 'follow_up' => $i->follow_up, 'deadline' => $i->deadline?->toDateString(), 'status' => $i->status];
    }

    /**
     * The quarter's kendala, solusi and RTL of each RK, built from its months' kendala ("Okt: …" one line each), and the
     * latest deadline among them. The PJ's own quarter text wins where there is one; an emptied field takes these again.
     *
     * @return Collection<int, array{obstacle: ?string, solution: ?string, follow_up_plan: ?string, deadline: ?string}>
     */
    private function quarterIssues(Team $team, int $year, int $quarter): Collection
    {
        $short = [1 => 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
        $lines = fn (Collection $issues, string $field) => self::joinLines($issues->filter(fn (TeamIssue $i) => filled($i->{$field}))
            ->map(fn (TeamIssue $i) => $short[$i->month].': '.trim((string) $i->{$field})));

        return $this->issues($team, $year, range($quarter * 3 - 2, $quarter * 3))->groupBy('performance_plan_id')
            ->map(fn (Collection $issues) => [
                'obstacle' => $lines($issues, 'issue'),
                'solution' => $lines($issues, 'solution'),
                'follow_up_plan' => $lines($issues, 'follow_up'),
                'deadline' => $issues->max(fn (TeamIssue $i) => $i->deadline?->toDateString()),
            ]);
    }

    /**
     * Quarterly recap (FRA): numbers from the months, text and follow-up from the PJ.
     *
     * @return array<int, array<string, mixed>>
     */
    public function quarterly(Team $team, int $year, int $quarter): array
    {
        $overrides = RecapOverride::query()
            ->with(['followUpPic', 'confirmedBy'])
            ->where('team_id', $team->id)
            ->where('period_type', 'quarter')
            ->where('period_year', $year)
            ->where('period_quarter', $quarter)
            ->get()
            ->keyBy(fn (RecapOverride $o) => self::rowKey($o->performance_plan_id, $o->project_id));
        $fromMonths = $this->quarterIssues($team, $year, $quarter);

        return array_map(fn (array $segment) => [
            ...$segment,
            'rows' => array_map(function (array $row) use ($fromMonths) {
                $months = $fromMonths->get($row['performance_plan_id']);
                if ($months === null) {
                    return $row;
                }

                return [
                    ...$row,
                    'obstacle' => filled($row['obstacle']) ? $row['obstacle'] : $months['obstacle'],
                    'solution' => filled($row['solution']) ? $row['solution'] : $months['solution'],
                    'follow_up_plan' => filled($row['follow_up_plan']) ? $row['follow_up_plan'] : $months['follow_up_plan'],
                    'follow_up_deadline' => $row['follow_up_deadline'] ?? $months['deadline'],
                ];
            }, $segment['rows']),
        ], $this->segments($team, 'quarter', Carbon::create($year, ($quarter - 1) * 3 + 1, 1), $overrides));
    }

    /**
     * Per member: how many plan items they have in the week and how many already
     * carry a capaian.
     *
     * @return array<int, array{employee_id: int, name: string, total: int, saved: int, status: string}>
     */
    public function memberCompleteness(Team $team, string $weekStart): array
    {
        $start = Carbon::parse($weekStart)->startOfWeek(Carbon::MONDAY);
        $items = $this->items($team, 'week', $start, $start->copy()->endOfWeek(Carbon::SUNDAY))->groupBy('employee_id');

        return $team->members()->orderBy('employees.name')->get()->map(function (Employee $member) use ($items) {
            $mine = $items->get($member->id, collect());
            $total = $mine->count();
            $done = $mine->whereNotNull('capaian')->count();

            return [
                'employee_id' => $member->id,
                'name' => $member->display_name ?? $member->name,
                'total' => $total,
                'saved' => $done,
                'status' => match (true) {
                    $total === 0 => 'no_activity',
                    $done >= $total => 'complete',
                    $done === 0 => 'empty',
                    default => 'partial',
                },
            ];
        })->values()->all();
    }

    /** The week of the team's latest plan item, or null when there is none. */
    public function defaultWeekStart(Team $team): ?string
    {
        $latest = PlanItem::where('team_id', $team->id)->where('status', '!=', 'cancelled')->max('date_start');

        return $latest ? Carbon::parse($latest)->startOfWeek(Carbon::MONDAY)->toDateString() : null;
    }

    /** The month of the team's latest plan item. */
    public function latestPeriod(Team $team): ?Carbon
    {
        $latest = PlanItem::where('team_id', $team->id)->where('status', '!=', 'cancelled')->max('date_start');

        return $latest ? Carbon::parse($latest) : null;
    }

    /** Identity of one recap row: an RK within a Projek (project may be null). */
    public static function rowKey(int $planId, ?int $projectId): string
    {
        return $planId.':'.($projectId ?? '');
    }

    /** @return Collection<string, RecapOverride> */
    private function noOverrides(): Collection
    {
        return collect();
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function range(string $type, Carbon $start): array
    {
        return match ($type) {
            'week' => [$start->copy()->startOfWeek(Carbon::MONDAY), $start->copy()->startOfWeek(Carbon::MONDAY)->endOfWeek(Carbon::SUNDAY)],
            'month' => [$start->copy()->startOfMonth(), $start->copy()->endOfMonth()],
            default => [$start->copy()->firstOfQuarter(), $start->copy()->lastOfQuarter()],
        };
    }

    /**
     * The team's plan items of a period, each counted once, in the period its start date falls in. A kegiatan that runs for a month is
     * one kegiatan of the first week and of the month, not one per week, so target and capaian are never summed twice. The member's own
     * Rekap Mingguan page still lists it in every week it runs, marked "Lanjutan".
     *
     * @return Collection<int, PlanItem>
     */
    private function items(Team $team, string $type, Carbon $from, Carbon $to): Collection
    {
        return PlanItem::query()
            ->where('team_id', $team->id)
            ->where('status', '!=', 'cancelled')
            ->whereDate('date_start', '>=', $from->toDateString())->whereDate('date_start', '<=', $to->toDateString())
            ->with(['employee:id,name,display_name', 'performancePlan.project', 'performancePlan.team', 'project'])
            ->orderBy('date_start')
            ->orderBy('id')
            ->get();
    }

    /** @return Collection<int, PerformancePlan> */
    private function teamPlans(Team $team): Collection
    {
        return PerformancePlan::with('project')
            ->where(fn (Builder $q) => $q->where('team_id', $team->id)->orWhereHas('project', fn (Builder $p) => $p->where('team_id', $team->id)))
            ->get();
    }

    /**
     * One entry per member: their kegiatan, each with its sentences (the uraian capaian, else the kegiatan) and its own
     * target, capaian and satuan. The numbers are not added up: kegiatan with different satuan (7 Kali and 100 persen)
     * made one meaningless total (asked 2026-11-30).
     *
     * @param  Collection<int, PlanItem>  $items
     * @return list<array<string, mixed>>
     */
    private function entries(Collection $items): array
    {
        return $items->groupBy('employee_id')
            ->map(function (Collection $mine) {
                $kegiatan = $mine->map(function (PlanItem $i) {
                    $own = self::sentences($i->capaian_note);

                    // The kegiatan name always goes along: a short uraian ("Monitoring telah dilakukan") alone does not say what was done.
                    return [
                        'id' => $i->id,
                        'description' => trim((string) $i->description),
                        'date_start' => Carbon::parse($i->date_start)->toDateString(),
                        'date_end' => Carbon::parse($i->date_end ?? $i->date_start)->toDateString(),
                        'from_note' => $own->isNotEmpty(),
                        'lines' => ($own->isNotEmpty() ? $own : self::sentences($i->description))->values()->all(),
                        'target' => $i->target !== null ? (float) $i->target : null,
                        'capaian' => $i->capaian !== null ? (float) $i->capaian : null,
                        'unit' => $i->target_unit,
                    ];
                })->values();

                return [
                    'employee_id' => $mine->first()->employee_id,
                    'name' => $mine->first()->employee?->display_name ?? $mine->first()->employee?->name ?? 'Anggota',
                    'lines' => $kegiatan->flatMap(fn (array $k) => $k['lines'])->values()->all(),
                    'items' => $mine->count(),
                    'kegiatan' => $kegiatan->all(),
                ];
            })
            ->sortBy(fn (array $entry) => mb_strtolower($entry['name']))
            ->values()
            ->all();
    }

    /**
     * @return Collection<int, string>
     */
    public static function sentences(?string $text): Collection
    {
        return collect(preg_split('/(?<=[.!?])\s+|\R+/u', trim((string) $text)) ?: [])
            ->map(fn (string $s) => trim($s))
            ->filter(fn (string $s) => $s !== '' && $s !== '-')
            ->values();
    }

    /**
     * The weekly paraphrases of a month per RK, for the monthly panel to read.
     *
     * @return Collection<int, list<array{label: string, start: string, paraphrase: string}>>
     */
    private function weekParaphrases(Team $team, Carbon $from, Carbon $to): Collection
    {
        return RkRecap::query()
            ->where('team_id', $team->id)
            ->where('period_type', 'week')
            ->whereDate('period_start', '>=', $from->toDateString())
            ->whereDate('period_start', '<=', $to->toDateString())
            ->whereNotNull('paraphrase')
            ->orderBy('period_start')
            ->inOrder()
            ->get()
            ->groupBy('performance_plan_id')
            ->map(fn (Collection $weeks) => $weeks->map(fn (RkRecap $w) => [
                // A week with several entries labels each one: "9 Nov #2".
                'label' => Carbon::parse($w->period_start)->locale('id')->translatedFormat('j M').(($w->position ?? 1) > 1 ? ' #'.$w->position : ''),
                'start' => Carbon::parse($w->period_start)->toDateString().'#'.($w->position ?? 1),
                'paraphrase' => (string) $w->paraphrase,
            ])->values()->all());
    }

    /**
     * Rows grouped by Projek, then by RK.
     *
     * @param  Collection<string, RecapOverride>  $overrides
     * @return array<int, array<string, mixed>>
     */
    private function segments(Team $team, string $type, Carbon $start, Collection $overrides, ?Collection $extraPlanIds = null): array
    {
        [$from, $to] = $this->range($type, $start);
        $items = $this->items($team, $type, $from, $to)->groupBy('performance_plan_id');
        $recaps = $type === 'quarter'
            ? $this->monthRecaps($team, $from, $to)
            : RkRecap::forPeriod($team->id, $type, $from->toDateString())->inOrder()->get()->groupBy('performance_plan_id');

        $planIds = $items->keys()->merge($recaps->keys())->merge($extraPlanIds ?? collect())->unique();
        $plans = PerformancePlan::with('project', 'team')->whereIn('id', $planIds)->get();

        return $plans
            ->map(fn (PerformancePlan $plan) => $this->row($plan, $items->get($plan->id, collect()), $recaps->get($plan->id, collect()), $type, $overrides))
            ->groupBy(fn (array $row) => $row['project_id'] ?? 0)
            ->map(function (Collection $rows) {
                $project = $rows->first()['project_id'] ? Project::find($rows->first()['project_id']) : null;

                return [
                    'project_id' => $project?->id,
                    'project_name' => $project?->name ?? $rows->first()['team_name'] ?? '—',
                    // The ketua tim's RK the Projek hangs under (kipApp proyek.rencanakinerjaketua).
                    'leader_rk' => $project?->leader_rk,
                    'rows' => $rows->sortBy(fn (array $r) => mb_strtolower($r['rk_description']))->values()->all(),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * The monthly recaps inside a quarter, per RK.
     *
     * @return Collection<int, Collection<int, RkRecap>>
     */
    private function monthRecaps(Team $team, Carbon $from, Carbon $to): Collection
    {
        return RkRecap::query()
            ->where('team_id', $team->id)
            ->where('period_type', 'month')
            ->whereDate('period_start', '>=', $from->toDateString())
            ->whereDate('period_start', '<=', $to->toDateString())
            ->get()
            ->groupBy('performance_plan_id');
    }

    /**
     * @param  Collection<int, PlanItem>  $items
     * @param  Collection<int, RkRecap>  $recaps  one for a week or month, up to three for a quarter
     * @param  Collection<string, RecapOverride>  $overrides
     * @return array<string, mixed>
     */
    private function row(PerformancePlan $plan, Collection $items, Collection $recaps, string $type, Collection $overrides): array
    {
        $project = $items->first()?->project ?? $plan->project;
        $projectId = $project?->id;

        // The PJ's own numbers win; without them the members' numbers are summed.
        $pjTarget = $recaps->whereNotNull('target');
        $pjCapaian = $recaps->whereNotNull('capaian');
        $target = $pjTarget->isNotEmpty() ? (float) $pjTarget->sum('target') : (float) $items->sum('target');
        $realization = $pjCapaian->isNotEmpty() ? (float) $pjCapaian->sum('capaian') : (float) $items->sum('capaian');
        $hasNumbers = $pjTarget->isNotEmpty() || $items->whereNotNull('target')->isNotEmpty();
        $unit = $recaps->pluck('target_unit')->filter()->last() ?? $items->pluck('target_unit')->filter()->first() ?? $plan->target_unit;

        // The RK's percent is the average of the percent of each paraphrase entry the PJ wrote: entries may count in
        // different satuan, so their numbers are never added up (asked 2026-12-01). A quarter averages the entries of
        // its months; with none from the PJ it averages the percent of each member's kegiatan. A week or month without
        // PJ numbers keeps the members' numbers summed, as before.
        $entryPercents = $recaps->map(fn (RkRecap $r) => RkRecap::percent($r->target, $r->capaian))->filter(fn ($p) => $p !== null);
        $itemPercents = $items->map(fn (PlanItem $i) => RkRecap::percent($i->target, $i->capaian))->filter(fn ($p) => $p !== null);
        $achievement = match (true) {
            $entryPercents->isNotEmpty() => round($entryPercents->avg(), 2),
            $type === 'quarter' => $itemPercents->isNotEmpty() ? round($itemPercents->avg(), 2) : null,
            default => $hasNumbers && $target > 0 ? round($realization / $target * 100, 2) : null,
        };

        $override = $overrides->get(self::rowKey($plan->id, $projectId)) ?? $overrides->get(self::rowKey($plan->id, null));
        $entries = $type === 'quarter' ? [] : self::recapEntries($recaps);
        $paraphrase = $type === 'quarter'
            ? $override?->uraian
            : self::joinLines(collect($entries)->pluck('paraphrase'));
        // A quarter row is confirmed by the PJ; a week or month row counts as done once its paraphrase is written.
        $locked = $type === 'quarter' ? $override?->confirmed_at !== null : filled($paraphrase);

        $row = [
            'row_key' => self::rowKey($plan->id, $projectId),
            'performance_plan_id' => $plan->id,
            'project_id' => $projectId,
            'team_name' => $plan->team?->name,
            'pic_employee_id' => $plan->pic_employee_id,
            'rk_code' => $plan->code,
            'rk_description' => $plan->description ?? '—',
            'target' => $target,
            'realization' => $realization,
            'achievement' => $achievement,
            'target_unit' => $unit,
            // Week and month: the PJ's paraphrase entries, one line of the meeting sheet each.
            'entries' => $entries,
            'uraian_aggregated' => self::joinLines($items->map(fn (PlanItem $i) => $i->capaian_note ?: $i->description)),
            // The permasalahan the members and the PJ wrote on the kegiatan, one line per person, for the meeting sheet.
            'kendala_aggregated' => self::joinLines($items->filter(fn (PlanItem $i) => filled($i->kendala))->map(fn (PlanItem $i) => ($i->employee?->display_name ?? $i->employee?->name).': '.trim((string) $i->kendala))),
            'pj_uraian' => $paraphrase,
            'is_overridden' => filled($paraphrase),
            'is_confirmed' => $locked,
            'confirmed_by' => $type === 'quarter'
                ? ($override?->confirmedBy?->display_name ?? $override?->confirmedBy?->name)
                : null,
            'contributors' => $items->map(fn (PlanItem $i) => $i->employee?->display_name ?? $i->employee?->name)->filter()->unique()->values()->all(),
            'obstacle' => $override?->obstacle,
            'solution' => $override?->solution,
            'follow_up_plan' => $override?->follow_up_plan,
        ];

        if ($type === 'quarter') {
            $row['follow_up_evidence_url'] = $override?->follow_up_evidence_url;
            $row['follow_up_pic'] = $override?->followUpPic?->display_name ?? $override?->followUpPic?->name;
            $row['follow_up_pic_employee_id'] = $override?->follow_up_pic_employee_id;
            $row['follow_up_deadline'] = $override?->follow_up_deadline?->toDateString();
        }

        return $row;
    }

    /**
     * The PJ's paraphrase entries of one RK in one week or month, in order, each with its own numbers and percent.
     *
     * @param  Collection<int, RkRecap>  $recaps
     * @return list<array{position: int, paraphrase: ?string, target: ?float, target_unit: ?string, capaian: ?float, achievement: ?float}>
     */
    private static function recapEntries(Collection $recaps): array
    {
        return $recaps->values()->map(fn (RkRecap $r, int $i) => [
            'position' => $i + 1,
            'paraphrase' => $r->paraphrase,
            'target' => $r->target !== null ? (float) $r->target : null,
            'target_unit' => $r->target_unit,
            'capaian' => $r->capaian !== null ? (float) $r->capaian : null,
            'achievement' => RkRecap::percent($r->target, $r->capaian),
        ])->all();
    }

    /**
     * @param  Collection<int, string|null>  $values
     */
    private static function joinLines(Collection $values): ?string
    {
        $joined = $values->filter(fn ($v) => filled($v))->map(fn ($v) => trim((string) $v))->implode("\n");

        return $joined === '' ? null : $joined;
    }
}
