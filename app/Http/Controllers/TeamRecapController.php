<?php

namespace App\Http\Controllers;

use App\Actions\Kinetik\BuildAttentionItemsAction;
use App\Actions\Kinetik\BuildMeetingSummaryAction;
use App\Actions\Kinetik\SaveRkRecapAction;
use App\Http\Controllers\Concerns\ResolvesTeams;
use App\Models\Employee;
use App\Models\PerformancePlan;
use App\Models\PlanItem;
use App\Models\Project;
use App\Models\RecapLock;
use App\Models\RecapOverride;
use App\Models\RecapSummary;
use App\Models\RkRecap;
use App\Models\Team;
use App\Models\TeamRecapEvidence;
use App\Models\User;
use App\Rules\CapaianWithinTarget;
use App\Services\Kinetik\RecapAggregator;
use App\Services\Kinetik\WeekSnapshot;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class TeamRecapController extends Controller
{
    use ResolvesTeams;

    private const LOCKED_MESSAGE = 'Rekap periode ini sudah dikunci PJ. Buka kunci terlebih dahulu untuk mengubah.';

    public function __construct(private readonly RecapAggregator $aggregator) {}

    // ── Team weekly recap ────────────────────────────────────────────────────

    public function weekly(Request $request): Response
    {
        $employee = $request->user()->employee;
        $teams = $this->teamsFor($request);
        $team = $this->selectedTeam($request, $teams, $employee);

        // The page opens on the months of a year, then the weeks of the chosen month, then one week.
        if ($request->query('week') === null) {
            $year = $request->query('year') !== null
                ? (int) $request->query('year')
                : (($team ? $this->aggregator->latestPeriod($team) : null) ?? now())->year;
            $month = $request->query('month') !== null ? (int) $request->query('month') : null;

            return Inertia::render('Kinetik/TeamWeeklyRecap', [
                'teams' => $this->teamOptions($teams),
                'selectedTeamId' => $team?->id,
                'view' => $month === null ? 'months' : 'weeks',
                'periods' => $team ? ($month === null ? $this->monthRows($team, $year) : $this->weekRows($team, $year, $month)) : [],
                'year' => $year,
                'month' => $month,
                'panels' => [],
                'evidences' => [],
                'weekStart' => '',
                'weekEnd' => '',
                'prevWeek' => '',
                'nextWeek' => '',
                'canManage' => $team !== null && $employee !== null && $this->isPj($employee, $team->id),
                'currentEmployeeId' => $employee?->id,
                'members' => [],
                'plans' => [],
            ]);
        }

        $monday = Carbon::parse($request->query('week'))->startOfWeek(Carbon::MONDAY);
        $weekStart = $monday->toDateString();

        $evidences = $team
            ? TeamRecapEvidence::where('team_id', $team->id)
                ->where('period_type', 'week')
                ->whereDate('week_start', $weekStart)
                ->latest()
                ->get()
            : collect();

        // A plain member reads the results of the meeting only, so nothing per member is built for them.
        $memberView = $this->memberView($request, $team);
        $full = $team !== null && ! $memberView;

        return Inertia::render('Kinetik/TeamWeeklyRecap', [
            'teams' => $this->teamOptions($teams),
            'selectedTeamId' => $team?->id,
            'view' => 'detail',
            'periods' => [],
            'year' => $monday->year,
            'month' => $monday->month,
            'memberView' => $memberView,
            // The PJ reads the same rows as a sheet ("Tabel Rapat Mingguan"); a member reads the results without the members' own text.
            'results' => $team === null ? [] : ($memberView ? $this->meetingResults($this->aggregator->weekly($team, $weekStart)) : $this->aggregator->weekly($team, $weekStart)),
            'panels' => $full ? $this->aggregator->panels($team, 'week', $monday) : [],
            'evidences' => $evidences,
            'weekStart' => $weekStart,
            'weekEnd' => $monday->copy()->endOfWeek(Carbon::SUNDAY)->toDateString(),
            'prevWeek' => $monday->copy()->subWeek()->toDateString(),
            'nextWeek' => $monday->copy()->addWeek()->toDateString(),
            'canManage' => $team !== null && $employee !== null && $this->isPj($employee, $team->id),
            'currentEmployeeId' => $employee?->id,
            'members' => $full ? $this->aggregator->memberCompleteness($team, $weekStart) : [],
            'plans' => $full ? $this->weekPlans($team, $monday) : [],
            'lastPlans' => $full ? $this->weekPlans($team, $monday->copy()->subWeek()) : [],
            'lastWeekStart' => $monday->copy()->subWeek()->toDateString(),
            'lastWeekEnd' => $monday->copy()->subWeek()->endOfWeek(Carbon::SUNDAY)->toDateString(),
            // Members without any kegiatan in the week, so the meeting sees who did not plan.
            'noPlan' => $full ? [
                'last' => $this->membersWithoutPlan($team, $monday->copy()->subWeek()),
                'this' => $this->membersWithoutPlan($team, $monday),
            ] : ['last' => [], 'this' => []],
        ]);
    }

    /** @return list<array{employee_id: int, name: string}> active members with no kegiatan overlapping the week */
    private function membersWithoutPlan(Team $team, Carbon $monday): array
    {
        $planned = PlanItem::where('team_id', $team->id)
            ->duringWeek($monday->toDateString(), $monday->copy()->endOfWeek(Carbon::SUNDAY)->toDateString())
            ->pluck('employee_id')->unique();

        return $team->members()->where('employees.is_active', true)->whereNotIn('employees.id', $planned)->orderBy('employees.name')->get()
            ->map(fn (Employee $m) => ['employee_id' => $m->id, 'name' => $m->display_name ?? $m->name])->values()->all();
    }

    /**
     * What each member plans or did this week, read only, for the PJ's weekly meeting.
     *
     * @return list<array<string, mixed>>
     */
    private function weekPlans(Team $team, Carbon $monday): array
    {
        return PlanItem::where('team_id', $team->id)
            ->duringWeek($monday->toDateString(), $monday->copy()->endOfWeek(Carbon::SUNDAY)->toDateString())
            ->with(['employee:id,name,display_name', 'performancePlan:id,description', 'weekSnapshots'])
            ->orderBy('date_start')
            ->get()
            ->sortBy(fn (PlanItem $p) => $p->employee?->display_name ?? $p->employee?->name)
            ->map(function (PlanItem $p) use ($monday) {
                // A kegiatan that runs for several weeks shows what was recorded for this week.
                $view = WeekSnapshot::of($p, $monday);

                return [
                    'id' => $p->id,
                    'employee_id' => $p->employee_id,
                    'employee_name' => $p->employee?->display_name ?? $p->employee?->name ?? '-',
                    'description' => $p->description,
                    'rk_name' => $p->performancePlan?->description,
                    'date_start' => Carbon::parse($p->date_start)->toDateString(),
                    'date_end' => Carbon::parse($p->date_end)->toDateString(),
                    'target' => $p->target !== null ? (float) $p->target : null,
                    'target_unit' => $p->target_unit,
                    'capaian' => $view['capaian'],
                    'capaian_note' => $p->capaian_note,
                    'kendala' => $view['kendala'],
                    'progress' => $view['progress'],
                    'multi_week' => $p->spansWeeks(),
                    'continued' => Carbon::parse($p->date_start)->lt($monday),
                    'evidence_url' => $p->evidence_url,
                    'status' => $p->status,
                    'stage' => $p->stage()->value,
                    'in_kipapp' => $p->kip_external_id !== null,
                    'sent' => $p->kip_sent_at !== null,
                ];
            })->values()->all();
    }

    // ── Team monthly recap ───────────────────────────────────────────────────

    public function monthly(Request $request): Response
    {
        $employee = $request->user()->employee;
        $teams = $this->teamsFor($request);
        $team = $this->selectedTeam($request, $teams, $employee);

        $year = $request->query('year') !== null
            ? (int) $request->query('year')
            : (($team ? $this->aggregator->latestPeriod($team) : null) ?? now())->year;

        // No month in the address: show the list of months. A month opens its detail.
        if ($request->query('month') === null) {
            return Inertia::render('Kinetik/MonthlyRecap', [
                'teams' => $this->teamOptions($teams),
                'selectedTeamId' => $team?->id,
                'view' => 'list',
                'months' => $team ? $this->monthRows($team, $year) : [],
                'panels' => [],
                'year' => $year,
                'month' => null,
                'canManage' => $team !== null && $employee !== null && $this->isPj($employee, $team->id),
                'currentEmployeeId' => $employee?->id,
            ]);
        }

        $month = (int) $request->query('month');
        $memberView = $this->memberView($request, $team);

        return Inertia::render('Kinetik/MonthlyRecap', [
            'view' => 'detail',
            'months' => [],
            'teams' => $this->teamOptions($teams),
            'selectedTeamId' => $team?->id,
            'memberView' => $memberView,
            // The PJ reads the same rows as a sheet ("Tabel Rapat Bulanan"); a member reads the results without the members' own text.
            'results' => $team === null ? [] : ($memberView ? $this->meetingResults($this->aggregator->monthly($team, $year, $month)) : $this->aggregator->monthly($team, $year, $month)),
            'evidences' => $team ? TeamRecapEvidence::where('team_id', $team->id)->where('period_type', 'month')
                ->where('period_year', $year)->where('period_month', $month)->latest()->get() : [],
            'panels' => $team !== null && ! $memberView ? $this->aggregator->panels($team, 'month', Carbon::create($year, $month, 1)) : [],
            'year' => $year,
            'month' => $month,
            'canManage' => $team !== null && $employee !== null && $this->isPj($employee, $team->id),
            'currentEmployeeId' => $employee?->id,
        ]);
    }

    /**
     * One row per month of the year: how many kegiatan the members planned, how many RK they
     * touch, and how many of those RK have a paraphrase.
     *
     * @return list<array{month: int, key: int, current: bool, label: string, activities: int, rks: int, written: int}>
     */
    private function monthRows(Team $team, int $year): array
    {
        $planItems = PlanItem::where('team_id', $team->id)->where('status', '!=', 'cancelled')
            ->whereDate('date_start', '>=', "{$year}-01-01")->whereDate('date_start', '<=', "{$year}-12-31")
            ->get(['date_start', 'performance_plan_id'])
            ->groupBy(fn ($p) => (int) Carbon::parse($p->date_start)->month);

        $recaps = RkRecap::where('team_id', $team->id)->where('period_type', 'month')
            ->whereDate('period_start', '>=', "{$year}-01-01")->whereDate('period_start', '<=', "{$year}-12-31")
            ->get(['period_start', 'paraphrase'])
            ->groupBy(fn ($r) => (int) Carbon::parse($r->period_start)->month);

        return collect(range(1, 12))->map(fn (int $m) => [
            'month' => $m,
            'key' => $m,
            'current' => $year === now()->year && $m === now()->month,
            'label' => Carbon::create($year, $m, 1)->locale('id')->translatedFormat('F'),
            'activities' => ($planItems[$m] ?? collect())->count(),
            'rks' => ($planItems[$m] ?? collect())->pluck('performance_plan_id')->unique()->count(),
            'written' => ($recaps[$m] ?? collect())->filter(fn ($r) => filled($r->paraphrase))->count(),
        ])->all();
    }

    /**
     * The weeks (Monday to Sunday) that touch a month, with the same counts as monthRows().
     *
     * @return list<array{key: string, label: string, current: bool, activities: int, rks: int, written: int}>
     */
    private function weekRows(Team $team, int $year, int $month): array
    {
        $first = Carbon::create($year, $month, 1)->startOfWeek(Carbon::MONDAY);
        $last = Carbon::create($year, $month, 1)->endOfMonth();
        $starts = [];
        for ($d = $first->copy(); $d->lte($last); $d->addWeek()) {
            $starts[] = $d->toDateString();
        }

        $items = PlanItem::where('team_id', $team->id)->where('status', '!=', 'cancelled')
            ->whereDate('date_start', '>=', $starts[0])->whereDate('date_start', '<=', Carbon::parse(end($starts))->endOfWeek(Carbon::SUNDAY)->toDateString())
            ->get(['date_start', 'performance_plan_id'])
            ->groupBy(fn ($p) => Carbon::parse($p->date_start)->startOfWeek(Carbon::MONDAY)->toDateString());

        $recaps = RkRecap::where('team_id', $team->id)->where('period_type', 'week')->whereIn('period_start', $starts)
            ->get(['period_start', 'paraphrase'])
            ->groupBy(fn ($r) => Carbon::parse($r->period_start)->toDateString());

        $thisWeek = now()->startOfWeek(Carbon::MONDAY)->toDateString();

        return collect($starts)->map(fn (string $start) => [
            'key' => $start,
            'label' => Carbon::parse($start)->locale('id')->translatedFormat('j M').' – '.Carbon::parse($start)->endOfWeek(Carbon::SUNDAY)->locale('id')->translatedFormat('j M Y'),
            'current' => $start === $thisWeek,
            'activities' => ($items[$start] ?? collect())->count(),
            'rks' => ($items[$start] ?? collect())->pluck('performance_plan_id')->unique()->count(),
            'written' => ($recaps[$start] ?? collect())->filter(fn ($r) => filled($r->paraphrase))->count(),
        ])->all();
    }

    /**
     * The four quarters of a year: kegiatan planned, month RK paraphrases written, and whether the
     * quarter recap is locked.
     *
     * @return list<array{key: int, label: string, current: bool, activities: int, written: int, locked: int}>
     */
    private function quarterRows(Team $team, int $year): array
    {
        $items = PlanItem::where('team_id', $team->id)->where('status', '!=', 'cancelled')
            ->whereDate('date_start', '>=', "{$year}-01-01")->whereDate('date_start', '<=', "{$year}-12-31")
            ->pluck('date_start')
            ->countBy(fn ($d) => (int) Carbon::parse($d)->quarter);

        $recaps = RkRecap::where('team_id', $team->id)->where('period_type', 'month')
            ->whereDate('period_start', '>=', "{$year}-01-01")->whereDate('period_start', '<=', "{$year}-12-31")
            ->get(['period_start', 'paraphrase'])
            ->filter(fn ($r) => filled($r->paraphrase))
            ->countBy(fn ($r) => (int) Carbon::parse($r->period_start)->quarter);

        return collect([1, 2, 3, 4])->map(function (int $q) use ($team, $year, $items, $recaps) {
            $written = (int) ($recaps[$q] ?? 0);

            return [
                'key' => $q,
                'label' => "Triwulan {$q}",
                'current' => $year === now()->year && $q === now()->quarter,
                'activities' => (int) ($items[$q] ?? 0),
                'written' => $written,
                'locked' => RecapLock::forPeriod($team->id, 'quarter', $year, null, $q, null) ? max($written, 1) : 0,
            ];
        })->all();
    }

    // ── Team quarterly recap (FRA) ───────────────────────────────────────────

    public function quarterly(Request $request): Response
    {
        $employee = $request->user()->employee;
        $teams = $this->teamsFor($request);
        $team = $this->selectedTeam($request, $teams, $employee);

        $year = $request->query('year') !== null
            ? (int) $request->query('year')
            : (($team ? $this->aggregator->latestPeriod($team) : null) ?? now())->year;

        // No quarter in the address: show the four quarters of the year. One opens its detail.
        if ($request->query('quarter') === null) {
            return Inertia::render('Kinetik/QuarterlyRecap', [
                'teams' => $this->teamOptions($teams),
                'selectedTeamId' => $team?->id,
                'view' => 'list',
                'periods' => $team ? $this->quarterRows($team, $year) : [],
                'segments' => [],
                'sections' => [],
                'summaries' => (object) [],
                'year' => $year,
                'quarter' => 1,
                'pics' => [],
                'canManage' => false,
                'canLock' => false,
                'lock' => null,
                'currentEmployeeId' => $employee?->id,
            ]);
        }

        $quarter = (int) $request->query('quarter');

        $segments = $team ? $this->aggregator->quarterly($team, $year, $quarter) : [];
        $memberView = $this->memberView($request, $team);
        $sections = $team ? $this->monthSections($team, $year, $quarter) : [];
        if ($memberView) {
            $segments = $this->meetingResults($segments);
            $sections = array_map(fn (array $s) => [...$s, 'segments' => $this->meetingResults($s['segments'])], $sections);
        }

        return Inertia::render('Kinetik/QuarterlyRecap', [
            'teams' => $this->teamOptions($teams),
            'selectedTeamId' => $team?->id,
            'view' => 'detail',
            'periods' => [],
            'segments' => $segments,
            'sections' => $sections,
            'summaries' => $team ? $this->summaries($team, 'quarter', $year, quarter: $quarter) : (object) [],
            'year' => $year,
            'quarter' => $quarter,
            'pics' => $team && ! $memberView ? $this->teamMemberOptions($team) : [],
            ...$this->lockProps($employee, $team, 'quarter', $year, quarter: $quarter),
            'currentEmployeeId' => $employee?->id,
        ]);
    }

    // ── All-teams overview (the head reads the whole office at once) ─────────

    /** Review Bersama is for the head, an admin and every PJ (a team leader), who sees the teams they belong to. */
    public static function canReview(?User $user): bool
    {
        if ($user === null) {
            return false;
        }
        if ($user->hasAnyRole(['admin', 'head'])) {
            return true;
        }
        $employee = $user->employee;

        return $employee !== null && (Team::where('leader_id', $employee->id)->exists()
            || $employee->teams()->wherePivot('role', 'leader')->exists());
    }

    /** One month of meetings for every team: written, bukti rapat. For the head, an admin and PJ. */
    public function meetings(Request $request, BuildMeetingSummaryAction $summary): Response
    {
        abort_unless(self::canReview($request->user()), 403);
        $v = $request->validate(['year' => ['nullable', 'integer', 'between:2020,2100'], 'month' => ['nullable', 'integer', 'between:1,12']]);
        $today = CarbonImmutable::now(config('app.schedule_timezone', 'Asia/Makassar'));
        $year = (int) ($v['year'] ?? $today->year);
        $month = (int) ($v['month'] ?? $today->month);

        return Inertia::render('Kinetik/MeetingSummary', [
            'year' => $year,
            'month' => $month,
            ...$summary->execute($this->teamsFor($request)->load('leader:id,name,display_name'), $year, $month, $today),
        ]);
    }

    public function overview(Request $request): Response
    {
        abort_unless(self::canReview($request->user()), 403);

        $validated = $request->validate([
            'period_type' => ['nullable', 'in:week,month,quarter'],
            'week' => ['nullable', 'date'],
            'year' => ['nullable', 'integer', 'between:2000,2100'],
            'month' => ['nullable', 'integer', 'between:1,12'],
            'quarter' => ['nullable', 'integer', 'between:1,4'],
            'tampil' => ['nullable', 'in:ringkasan,hasil'],
        ]);

        // The head reviews the office once a month: weekly and quarterly belong to the PJ and admins.
        $monthlyOnly = $request->user()->hasRole('head') && ! $request->user()->hasRole('admin');
        $type = $monthlyOnly ? 'month' : ($validated['period_type'] ?? 'month');
        $year = (int) ($validated['year'] ?? now()->year);
        $month = (int) ($validated['month'] ?? now()->month);
        $quarter = (int) ($validated['quarter'] ?? intdiv(now()->month - 1, 3) + 1);
        $weekStart = Carbon::parse($validated['week'] ?? now())->startOfWeek(Carbon::MONDAY)->toDateString();
        if ($type === 'week') {
            $year = (int) Carbon::parse($weekStart)->year;
        }

        // Every PJ reads every team here (read only), as the head does: the weekly meeting compares the teams.
        $teams = $this->reviewTeams()->map(function (Team $team) use ($type, $year, $month, $quarter, $weekStart) {
            $segments = match ($type) {
                'week' => $this->aggregator->weekly($team, $weekStart),
                'month' => $this->aggregator->monthly($team, $year, $month),
                'quarter' => $this->aggregator->quarterly($team, $year, $quarter),
            };
            $rows = collect($segments)->flatMap(fn (array $segment) => $segment['rows']);
            $onlyWritten = self::countsOnlyWritten($type, $rows);
            $bySegment = collect($segments)->keyBy(fn (array $segment) => $segment['project_id'] ?? 0)
                ->map(fn (array $segment) => $onlyWritten ? [...$segment, 'rows' => array_values(array_filter($segment['rows'], self::written(...)))] : $segment);
            $achievements = ($onlyWritten ? $rows->filter(self::written(...)) : $rows)->pluck('achievement')->filter(fn ($v) => $v !== null);
            $members = $type === 'week' ? collect($this->aggregator->memberCompleteness($team, $weekStart)) : null;
            $activeMembers = $members?->where('status', '!=', 'no_activity');

            return [
                'id' => $team->id,
                'name' => $team->name,
                'rows' => $rows->count(),
                'confirmed' => $rows->where('is_confirmed', true)->count(),
                'avg_achievement' => $achievements->isEmpty() ? null : round($achievements->avg(), 1),
                'locked' => $type === 'quarter' && RecapLock::forPeriod($team->id, $type, $year, $month, $quarter, $weekStart) !== null,
                'members_active' => $activeMembers?->count(),
                'members_complete' => $activeMembers?->where('status', 'complete')->count(),
                'leader' => $team->leader?->display_name ?? $team->leader?->name,
                'projects' => $this->overviewProjects($team, $year, $bySegment),
                // "Hasil rapat": only what the PJ wrote, for the meeting sheet of every team (week and month).
                'segments' => $type === 'quarter' ? [] : collect($segments)
                    ->map(fn (array $segment) => [...$segment, 'rows' => array_values(array_filter($segment['rows'], self::written(...)))])
                    ->filter(fn (array $segment) => $segment['rows'] !== [])
                    ->values()->all(),
            ];
        })->values();

        return Inertia::render('Kinetik/RecapOverview', [
            'periodType' => $type,
            'monthlyOnly' => $monthlyOnly,
            'year' => $year,
            'month' => $month,
            'quarter' => $quarter,
            'weekStart' => $weekStart,
            'weekEnd' => Carbon::parse($weekStart)->endOfWeek(Carbon::SUNDAY)->toDateString(),
            'teams' => $teams,
            'view' => $type !== 'quarter' && ($validated['tampil'] ?? null) === 'hasil' ? 'hasil' : 'ringkasan',
            'attention' => app(BuildAttentionItemsAction::class)->execute($this->teamsFor($request)),
        ]);
    }

    /**
     * Week and month: once the PJ has paraphrased any RK, the team's percent is the average of the paraphrased RK only,
     * the same rows as "Tabel Rapat Mingguan/Bulanan". RK nobody discussed (often 0% because members left capaian empty)
     * pulled MTI's November from 88.6% to 67.4% (asked 2026-11-30). A team with no paraphrase yet keeps every RK.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     */
    private static function countsOnlyWritten(string $type, Collection $rows): bool
    {
        return $type !== 'quarter' && $rows->contains(self::written(...));
    }

    /** @param  array<string, mixed>  $row */
    private static function written(array $row): bool
    {
        return trim((string) ($row['pj_uraian'] ?? '')) !== '';
    }

    /** @return Collection<int, Team> every team, for Review Bersama (the caller has passed canReview) */
    private function reviewTeams(): Collection
    {
        return Team::orderBy('name')->get();
    }

    /**
     * The team's projects for the overview: who is in charge (PIC) and how the
     * period looks. Recap rows without a Projek are listed last.
     *
     * @param  Collection<int|string, array<string, mixed>>  $bySegment  recap segments keyed by project id (0 = none)
     * @return array<int, array<string, mixed>>
     */
    private function overviewProjects(Team $team, int $year, Collection $bySegment): array
    {
        $summary = function (?array $segment): array {
            $rows = collect($segment['rows'] ?? []);
            $values = $rows->pluck('achievement')->filter(fn ($v) => $v !== null);

            return [
                'rows' => $rows->count(),
                'avg_achievement' => $values->isEmpty() ? null : round($values->avg(), 1),
            ];
        };

        $projects = $team->projects()
            ->with('leader:id,name,display_name')
            ->withCount('members')
            ->where('year', $year)
            ->orderBy('name')
            ->get()
            ->map(fn (Project $project) => [
                'id' => $project->id,
                'name' => $project->name,
                'leader' => $project->leader?->display_name ?? $project->leader?->name,
                'members' => $project->members_count,
                ...$summary($bySegment->get($project->id)),
            ]);

        if ($bySegment->has(0)) {
            $projects->push(['id' => null, 'name' => 'Tanpa projek', 'leader' => null, 'members' => null, ...$summary($bySegment->get(0))]);
        }

        return $projects->values()->all();
    }

    // ── Excel export (old Rapat Mingguan / Rapat Bulanan / FRA layout) ──────

    /**
     * Recap data for every team the viewer can see, one entry per team, so the
     * client can write a single office-wide sheet like the old spreadsheets.
     */
    public function export(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'period_type' => ['required', 'in:week,month,quarter'],
            'week' => ['nullable', 'date', 'required_if:period_type,week'],
            'year' => ['nullable', 'integer', 'required_unless:period_type,week'],
            'month' => ['nullable', 'integer', 'between:1,12', 'required_if:period_type,month'],
            'quarter' => ['nullable', 'integer', 'between:1,4', 'required_if:period_type,quarter'],
            'scope' => ['nullable', 'in:all'],
        ]);

        $type = $validated['period_type'];
        $weekStart = $type === 'week'
            ? Carbon::parse($validated['week'])->startOfWeek(Carbon::MONDAY)->toDateString()
            : null;

        // "Unduh Excel semua tim" (Review Bersama) carries every team for anyone allowed to review; the team pages keep their own teams.
        $reviewAll = ($validated['scope'] ?? null) === 'all' && self::canReview($request->user());
        $source = $reviewAll ? $this->reviewTeams() : $this->teamsFor($request);
        $teams = $source->map(function (Team $team) use ($type, $validated, $weekStart, $request, $reviewAll) {
            $segments = match ($type) {
                'week' => $this->aggregator->weekly($team, $weekStart),
                'month' => $this->aggregator->monthly($team, (int) $validated['year'], (int) $validated['month']),
                'quarter' => $this->aggregator->quarterly($team, (int) $validated['year'], (int) $validated['quarter']),
            };
            // "scope=all" is for reviewers only, so a plain member downloads the results of their own teams.
            if (! $reviewAll && $this->memberView($request, $team)) {
                $segments = $this->meetingResults($segments);
            }

            $evidences = $type === 'week'
                ? TeamRecapEvidence::where('team_id', $team->id)
                    ->where('period_type', 'week')
                    ->whereDate('week_start', $weekStart)
                    ->get(['type', 'title', 'url'])
                    ->groupBy('type')
                    ->map(fn (Collection $items) => $items->pluck('url')->values())
                : collect();

            return [
                'team_name' => $team->name,
                'segments' => $segments,
                'evidences' => $evidences,
            ];
        })->values();

        return response()->json([
            'period_type' => $type,
            'week_start' => $weekStart,
            'teams' => $teams,
        ]);
    }

    // ── Lock (PJ freezes a period before the meeting) ────────────────────────

    public function toggleLock(Request $request): RedirectResponse
    {
        $employee = $request->user()->employee;
        abort_if($employee === null, 403, 'Akun tidak terhubung ke data pegawai.');

        $validated = $request->validate([
            'team_id' => ['required', 'integer', 'exists:teams,id'],
            'period_type' => ['required', 'in:quarter'],
            'period_year' => ['required', 'integer'],
            'period_quarter' => ['required', 'integer', 'between:1,4'],
            'locked' => ['required', 'boolean'],
        ]);

        $this->authorizePj($employee, (int) $validated['team_id']);

        $existing = $this->lockFor($validated);

        if (! $validated['locked']) {
            $existing?->delete();

            return back()->with('success', 'Kunci rekap dibuka.');
        }

        if ($existing === null) {
            RecapLock::create([
                'team_id' => $validated['team_id'],
                'period_type' => 'quarter',
                'period_year' => $validated['period_year'],
                'period_quarter' => $validated['period_quarter'],
                'locked_by' => $employee->id,
            ]);
        }

        return back()->with('success', 'Rekap dikunci. Rekap tidak dapat diubah sampai kunci dibuka.');
    }

    // ── Evidence (notula / photo / attendance) ───────────────────────────────

    public function storeEvidence(Request $request): RedirectResponse
    {
        $employee = $request->user()->employee;
        abort_if($employee === null, 403, 'Akun tidak terhubung ke data pegawai.');

        $validated = $request->validate([
            'team_id' => ['required', 'integer', 'exists:teams,id'],
            'project_id' => ['nullable', 'integer', 'exists:projects,id'],
            'week_start' => ['required', 'date'],
            'type' => ['required', 'in:notula,photo,attendance'],
            'title' => ['nullable', 'string', 'max:255'],
            'url' => ['required', 'url', 'max:2048'],
        ]);

        $this->authorizePj($employee, (int) $validated['team_id']);

        $weekStart = Carbon::parse($validated['week_start']);

        TeamRecapEvidence::create([
            'team_id' => $validated['team_id'],
            'project_id' => $validated['project_id'] ?? null,
            'period_type' => 'week',
            'period_year' => (int) $weekStart->year,
            'week_start' => $weekStart->toDateString(),
            'type' => $validated['type'],
            'title' => $validated['title'] ?? null,
            'url' => $validated['url'],
            'uploaded_by' => $employee->id,
        ]);

        return back()->with('success', 'Bukti dukung berhasil ditambahkan.');
    }

    public function destroyEvidence(Request $request, TeamRecapEvidence $evidence): RedirectResponse
    {
        $employee = $request->user()->employee;
        abort_if($employee === null, 403, 'Akun tidak terhubung ke data pegawai.');

        $this->authorizePj($employee, $evidence->team_id);
        $evidence->delete();

        return back()->with('success', 'Bukti dukung berhasil dihapus.');
    }

    // ── Per-RK paraphrase, target and capaian (week, month) ─────────────────

    public function storeRk(Request $request, SaveRkRecapAction $action): RedirectResponse
    {
        // Several paraphrase entries per RK, each with its own numbers. A page still on the previous release sends one
        // paraphrase with its numbers at the top level: that is one entry.
        $data = $this->validatedRk($request, [
            'entries' => ['sometimes', 'array', 'max:20'],
            'entries.*.paraphrase' => ['nullable', 'string', 'max:5000'],
            'entries.*.target' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'entries.*.target_unit' => ['nullable', 'string', 'max:100'],
            'entries.*.capaian' => ['nullable', 'numeric', 'min:0', 'max:9999999999', new CapaianWithinTarget],
            'paraphrase' => ['nullable', 'string', 'max:5000'],
            'target' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'target_unit' => ['nullable', 'string', 'max:100'],
            'capaian' => ['nullable', 'numeric', 'min:0', 'max:9999999999', new CapaianWithinTarget],
            // The month's kendala of the RK. A solusi, RTL or deadline needs its permasalahan.
            'issues' => ['sometimes', 'array', 'max:20', 'prohibited_unless:period_type,month'],
            'issues.*.issue' => ['nullable', 'string', 'max:2000', 'required_with:issues.*.solution,issues.*.follow_up,issues.*.deadline'],
            'issues.*.solution' => ['nullable', 'string', 'max:2000'],
            'issues.*.follow_up' => ['nullable', 'string', 'max:2000'],
            'issues.*.deadline' => ['nullable', 'date'],
        ], ['issues.*.issue.required_with' => 'Isi permasalahannya dulu.']);
        $entries = array_key_exists('entries', $data)
            ? array_values($data['entries'])
            : [array_intersect_key($data, array_flip(['paraphrase', 'target', 'target_unit', 'capaian']))];

        $action->save($request->user()->employee, $data, $entries);
        // A page still on the previous release sends no kendala: those stay as they are.
        if (array_key_exists('issues', $data)) {
            $action->saveIssues($request->user()->employee, $data, array_values($data['issues']));
        }

        return back()->with('success', 'Rekap RK disimpan.');
    }

    /**
     * The shared part of the RK endpoints: the period and RK of a team, and the
     * actor being the PJ or the RK's PIC.
     *
     * @param  array<string, mixed>  $rules
     * @param  array<string, string>  $messages
     * @return array<string, mixed>
     */
    private function validatedRk(Request $request, array $rules = [], array $messages = []): array
    {
        $employee = $request->user()->employee;
        abort_if($employee === null, 403, 'Akun tidak terhubung ke data pegawai.');

        $data = $request->validate([
            'team_id' => ['required', 'integer', 'exists:teams,id'],
            'performance_plan_id' => ['required', 'integer', 'exists:performance_plans,id'],
            'period_type' => ['required', 'in:week,month'],
            'period_start' => ['required', 'date'],
            ...$rules,
        ], $messages);

        $plan = PerformancePlan::with('project')->findOrFail($data['performance_plan_id']);
        abort_unless(($plan->project?->team_id ?? $plan->team_id) === (int) $data['team_id'], 422, 'RK ini bukan milik tim yang dipilih.');
        $this->authorizeParaphrase($employee, (int) $data['team_id'], $plan);

        return $data;
    }

    // ── Paraphrase / FRA follow-up override ──────────────────────────────────

    public function storeOverride(Request $request): RedirectResponse
    {
        $employee = $request->user()->employee;
        abort_if($employee === null, 403, 'Akun tidak terhubung ke data pegawai.');

        $validated = $request->validate([
            'team_id' => ['required', 'integer', 'exists:teams,id'],
            'performance_plan_id' => ['required', 'integer', 'exists:performance_plans,id'],
            'project_id' => ['nullable', 'integer', 'exists:projects,id'],
            'period_type' => ['required', 'in:quarter'],
            'period_year' => ['required', 'integer'],
            'period_quarter' => ['required', 'integer', 'between:1,4'],
            'uraian' => ['nullable', 'string'],
            'obstacle' => ['nullable', 'string'],
            'solution' => ['nullable', 'string'],
            'follow_up_plan' => ['nullable', 'string'],
            'follow_up_evidence_url' => ['nullable', 'url', 'max:2048'],
            'follow_up_pic_employee_id' => ['nullable', 'integer', 'exists:employees,id'],
            'follow_up_deadline' => ['nullable', 'date'],
        ]);

        $plan = PerformancePlan::findOrFail((int) $validated['performance_plan_id']);
        $this->authorizeParaphrase($employee, (int) $validated['team_id'], $plan);
        $this->ensureUnlockedFor($validated);

        RecapOverride::updateOrCreate(
            [
                'team_id' => $validated['team_id'],
                'performance_plan_id' => $validated['performance_plan_id'],
                'project_id' => $validated['project_id'] ?? null,
                'period_type' => 'quarter',
                'period_year' => $validated['period_year'],
                'period_month' => null,
                'period_quarter' => $validated['period_quarter'],
                'week_start' => null,
            ],
            [
                // Only the fields the form sent.
                ...collect(['uraian', 'obstacle', 'solution', 'follow_up_plan', 'follow_up_evidence_url', 'follow_up_pic_employee_id', 'follow_up_deadline'])
                    ->filter(fn (string $field) => $request->exists($field))
                    ->mapWithKeys(fn (string $field) => [$field => $validated[$field] ?? null])
                    ->all(),
                'created_by' => $employee->id,
            ],
        );

        return back()->with('success', 'Rekap berhasil diparafrase.');
    }

    // ── Bulk confirm (achievement ≥ 100%) ────────────────────────────────────

    public function confirmBulk(Request $request): RedirectResponse
    {
        $employee = $request->user()->employee;
        abort_if($employee === null, 403, 'Akun tidak terhubung ke data pegawai.');

        $validated = $request->validate([
            'team_id' => ['required', 'integer', 'exists:teams,id'],
            'period_type' => ['required', 'in:quarter'],
            'period_year' => ['required', 'integer'],
            'period_quarter' => ['required', 'integer', 'between:1,4'],
            'performance_plan_ids' => ['required', 'array'],
            'performance_plan_ids.*' => ['integer', 'exists:performance_plans,id'],
            // Parallel to performance_plan_ids: the Projek of each row (nullable).
            'project_ids' => ['sometimes', 'array'],
            'project_ids.*' => ['nullable', 'integer', 'exists:projects,id'],
        ]);

        $this->authorizePj($employee, (int) $validated['team_id']);
        $this->ensureUnlockedFor($validated);

        $periodKey = [
            'team_id' => $validated['team_id'],
            'period_type' => $validated['period_type'],
            'period_year' => $validated['period_year'],
            'period_month' => null,
            'period_quarter' => $validated['period_quarter'],
            'week_start' => null,
        ];

        DB::transaction(function () use ($validated, $periodKey, $employee) {
            foreach ($validated['performance_plan_ids'] as $i => $planId) {
                RecapOverride::updateOrCreate(
                    array_merge($periodKey, [
                        'performance_plan_id' => $planId,
                        'project_id' => $validated['project_ids'][$i] ?? null,
                    ]),
                    ['confirmed_at' => now(), 'confirmed_by' => $employee->id],
                );
            }
        });

        $count = count($validated['performance_plan_ids']);

        return back()->with('success', "{$count} RK berhasil dikonfirmasi.");
    }

    // ── Confirm / unconfirm individual RK row ─────────────────────────────────

    public function confirmOverride(Request $request): RedirectResponse
    {
        $employee = $request->user()->employee;
        abort_if($employee === null, 403, 'Akun tidak terhubung ke data pegawai.');

        $validated = $request->validate([
            'team_id' => ['required', 'integer', 'exists:teams,id'],
            'performance_plan_id' => ['required', 'integer', 'exists:performance_plans,id'],
            'project_id' => ['nullable', 'integer', 'exists:projects,id'],
            'period_type' => ['required', 'in:quarter'],
            'period_year' => ['required', 'integer'],
            'period_quarter' => ['required', 'integer', 'between:1,4'],
            'confirmed' => ['required', 'boolean'],
        ]);

        $this->authorizePj($employee, (int) $validated['team_id']);
        $this->ensureUnlockedFor($validated);

        $key = [
            'team_id' => $validated['team_id'],
            'performance_plan_id' => $validated['performance_plan_id'],
            'project_id' => $validated['project_id'] ?? null,
            'period_type' => $validated['period_type'],
            'period_year' => $validated['period_year'],
            'period_month' => null,
            'period_quarter' => $validated['period_quarter'],
            'week_start' => null,
        ];

        RecapOverride::updateOrCreate($key, [
            'confirmed_at' => $validated['confirmed'] ? now() : null,
            'confirmed_by' => $validated['confirmed'] ? $employee->id : null,
        ]);

        return back()->with('success', $validated['confirmed'] ? 'RK dikonfirmasi.' : 'Konfirmasi dibatalkan.');
    }

    // ── Ringkasan per Projek (monthly / quarterly) ───────────────────────────

    /**
     * The PJ's narrative for one Projek in a month or quarter. Allowed until
     * the period is locked. An empty body removes it.
     */
    public function storeSummary(Request $request): RedirectResponse
    {
        $employee = $request->user()->employee;
        abort_if($employee === null, 403, 'Akun tidak terhubung ke data pegawai.');

        $validated = $request->validate([
            'team_id' => ['required', 'integer', 'exists:teams,id'],
            'project_id' => ['nullable', 'integer', 'exists:projects,id'],
            'period_type' => ['required', 'in:quarter'],
            'period_year' => ['required', 'integer', 'between:2000,2100'],
            'period_quarter' => ['required', 'integer', 'between:1,4'],
            'body' => ['nullable', 'string', 'max:10000'],
            'obstacle' => ['nullable', 'string', 'max:10000'],
            'solution' => ['nullable', 'string', 'max:10000'],
            'follow_up_plan' => ['nullable', 'string', 'max:10000'],
        ]);

        $this->authorizePj($employee, (int) $validated['team_id']);
        $this->ensureUnlockedFor($validated);

        $type = $validated['period_type'];
        $key = [
            'team_id' => (int) $validated['team_id'],
            'project_id' => $validated['project_id'] ?? null,
            'period_type' => $type,
            'period_year' => (int) $validated['period_year'],
            'period_month' => null,
            'period_quarter' => (int) $validated['period_quarter'],
        ];
        $text = collect(['body', 'obstacle', 'solution', 'follow_up_plan'])
            ->mapWithKeys(fn (string $field) => [$field => trim($validated[$field] ?? '') ?: null]);

        if ($text->filter()->isEmpty()) {
            RecapSummary::where($key)->delete();
        } else {
            RecapSummary::updateOrCreate($key, [...$text->all(), 'created_by' => $employee->id]);
        }

        return back()->with('success', 'Ringkasan projek disimpan.');
    }

    /**
     * Summaries of a period keyed by Projek id ("none" = RK without a Projek).
     *
     * @return array<string, array{body: ?string, obstacle: ?string, solution: ?string, follow_up_plan: ?string}>
     */
    private function summaries(Team $team, string $type, int $year, ?int $month = null, ?int $quarter = null): array
    {
        return RecapSummary::forPeriod($team->id, $type, $year, $month, $quarter)
            ->get()
            ->mapWithKeys(fn (RecapSummary $s) => [(string) ($s->project_id ?? 'none') => $s->only(['body', 'obstacle', 'solution', 'follow_up_plan'])])
            ->all();
    }

    /**
     * Read-only monthly recaps of a quarter.
     *
     * @return list<array{label: string, start: string, end: string, segments: array<int, array<string, mixed>>}>
     */
    private function monthSections(Team $team, int $year, int $quarter): array
    {
        return collect(range(($quarter - 1) * 3 + 1, $quarter * 3))
            ->map(fn (int $month) => [
                'label' => Carbon::create($year, $month, 1)->locale('id')->translatedFormat('F Y'),
                'start' => Carbon::create($year, $month, 1)->toDateString(),
                'end' => Carbon::create($year, $month, 1)->endOfMonth()->toDateString(),
                'segments' => $this->aggregator->monthly($team, $year, $month),
            ])
            ->all();
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /**
     * @return array<int, array{id: int, name: string}>
     */
    private function teamMemberOptions(Team $team): array
    {
        return $team->members()
            ->orderBy('employees.name')
            ->get()
            ->map(fn (Employee $e) => ['id' => $e->id, 'name' => $e->display_name ?? $e->name])
            ->all();
    }

    /**
     * Lock state for a rendered recap. `canManage` is false while locked so
     * every edit control hides; `canLock` lets the PJ still unlock.
     *
     * @return array{lock: array{locked_at: string|null, locked_by: string|null}|null, canManage: bool, canLock: bool}
     */
    private function lockProps(?Employee $employee, ?Team $team, string $type, int $year, ?int $month = null, ?int $quarter = null, ?string $weekStart = null): array
    {
        $lock = $team ? RecapLock::forPeriod($team->id, $type, $year, $month, $quarter, $weekStart) : null;
        $isPj = $team !== null && $employee !== null && $this->isPj($employee, $team->id);

        return [
            'lock' => $lock ? [
                'locked_at' => $lock->created_at?->toIso8601String(),
                'locked_by' => $lock->lockedBy?->display_name ?? $lock->lockedBy?->name,
            ] : null,
            'canManage' => $isPj && $lock === null,
            'canLock' => $isPj,
        ];
    }

    /**
     * @param  array<string, mixed>  $validated  period fields as validated by the recap endpoints
     */
    private function lockFor(array $validated): ?RecapLock
    {
        $type = $validated['period_type'];
        $weekStart = isset($validated['week_start']) ? Carbon::parse($validated['week_start'])->toDateString() : null;
        $year = $validated['period_year'] ?? ($weekStart ? Carbon::parse($weekStart)->year : null);

        return RecapLock::forPeriod(
            (int) $validated['team_id'],
            $type,
            (int) $year,
            isset($validated['period_month']) ? (int) $validated['period_month'] : null,
            isset($validated['period_quarter']) ? (int) $validated['period_quarter'] : null,
            $weekStart,
        );
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function ensureUnlockedFor(array $validated): void
    {
        if ($this->lockFor($validated) !== null) {
            throw new HttpResponseException(back()->with('error', self::LOCKED_MESSAGE));
        }
    }

    private function authorizePj(Employee $employee, int $teamId): void
    {
        abort_unless(
            $this->isPj($employee, $teamId),
            403,
            'Hanya PJ / Ketua Tim yang dapat mengelola bukti dan parafrase rekap.',
        );
    }

    /** Only the PJ writes the paraphrase of an RK (the owner asked on 11 Nov 2026); every member of the team reads it. */
    private function authorizeParaphrase(Employee $employee, int $teamId, PerformancePlan $plan): void
    {
        abort_unless($this->isPj($employee, $teamId), 403, 'Hanya PJ yang dapat mengisi parafrase rekap.');
    }

    /**
     * A plain member of the team (not its PJ, not the head, not an admin) reads the meeting results only: the PJ's
     * paraphrase and numbers per RK and the bukti rapat. The kegiatan, notes and names of the others never leave the server.
     */
    private function memberView(Request $request, ?Team $team): bool
    {
        if ($team === null || $request->user()->hasAnyRole(['admin', 'head'])) {
            return false;
        }
        $employee = $request->user()->employee;

        return $employee === null || ! $this->isPj($employee, $team->id);
    }

    /**
     * Recap segments as a plain member may read them: the RK rows without the text and names of the members.
     *
     * @param  array<int, array<string, mixed>>  $segments
     * @return array<int, array<string, mixed>>
     */
    private function meetingResults(array $segments): array
    {
        return array_map(fn (array $segment) => [
            ...$segment,
            'rows' => array_map(fn (array $row) => [...$row, 'uraian_aggregated' => null, 'kendala_aggregated' => null, 'contributors' => []], $segment['rows']),
        ], $segments);
    }
}
