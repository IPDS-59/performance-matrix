<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesTeams;
use App\Models\PerformancePlan;
use App\Models\Team;
use App\Models\TeamIssue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Kendala Bulanan": the problems of a team, month by month, for the quarter's analysis (the kendala, solusi, RTL,
 * PIC and batas waktu columns of the TW worksheet). Everyone who can see the team reads it; only its PJ writes.
 * A kendala may name one RK of the team; it then shows on that RK's row of the monthly recap.
 */
class TeamIssueController extends Controller
{
    use ResolvesTeams;

    public function index(Request $request): Response
    {
        $employee = $request->user()->employee;
        $teams = $this->teamsFor($request);
        $team = $this->selectedTeam($request, $teams, $employee);
        $year = (int) $request->query('year', now()->year);
        $quarter = min(4, max(1, (int) $request->query('quarter', now()->quarter)));
        $linksRk = TeamIssue::linksRk();
        $rkOptions = $team === null || ! $linksRk ? collect() : $this->rkOptions($team);
        $rkLabels = $rkOptions->pluck('label', 'value');

        $issues = $team === null ? [] : TeamIssue::where('team_id', $team->id)->where('year', $year)
            ->whereBetween('month', [$quarter * 3 - 2, $quarter * 3])->orderBy('month')->orderBy('id')->get()
            ->map(fn (TeamIssue $i) => [
                'id' => $i->id,
                'month' => $i->month,
                'performance_plan_id' => $linksRk ? $i->performance_plan_id : null,
                'rk_label' => $linksRk && $i->performance_plan_id ? $rkLabels->get($i->performance_plan_id) : null,
                'issue' => $i->issue,
                'solution' => $i->solution,
                'follow_up' => $i->follow_up,
                'pic' => $i->pic,
                'deadline' => $i->deadline?->toDateString(),
                'status' => $i->status,
                'evidence_url' => $i->evidence_url,
            ])->all();

        return Inertia::render('Kinetik/TeamIssues', [
            'teams' => $this->teamOptions($teams),
            'selectedTeamId' => $team?->id,
            'year' => $year,
            'quarter' => $quarter,
            'issues' => $issues,
            'rkOptions' => $rkOptions->values()->all(),
            'canManage' => $team !== null && $employee !== null && $this->isPj($employee, $team->id),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $team = Team::findOrFail($request->validate(['team_id' => ['required', 'integer']])['team_id']);
        $this->authorizePj($request, $team->id);
        $data = $this->validated($request, $team);

        TeamIssue::create($data + ['team_id' => $team->id, 'created_by' => $request->user()->employee->id]);

        return back()->with('success', 'Kendala disimpan.');
    }

    public function update(Request $request, TeamIssue $issue): RedirectResponse
    {
        $this->authorizePj($request, $issue->team_id);
        $issue->update($this->validated($request, $issue->team));

        return back()->with('success', 'Kendala diperbarui.');
    }

    public function destroy(Request $request, TeamIssue $issue): RedirectResponse
    {
        $this->authorizePj($request, $issue->team_id);
        $issue->delete();

        return back()->with('success', 'Kendala dihapus.');
    }

    private function authorizePj(Request $request, int $teamId): void
    {
        $employee = $request->user()->employee;
        abort_unless($employee !== null && $this->isPj($employee, $teamId), 403, 'Hanya PJ tim yang mengisi kendala bulanan.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, Team $team): array
    {
        $data = $request->validate([
            'year' => ['required', 'integer', 'between:2020,2099'],
            'month' => ['required', 'integer', 'between:1,12'],
            'performance_plan_id' => ['nullable', 'integer'],
            'issue' => ['required', 'string', 'max:2000'],
            'solution' => ['nullable', 'string', 'max:2000'],
            'follow_up' => ['nullable', 'string', 'max:2000'],
            'pic' => ['nullable', 'string', 'max:255'],
            'deadline' => ['nullable', 'date'],
            'status' => ['required', Rule::in(TeamIssue::STATUSES)],
            'evidence_url' => ['nullable', 'url', 'max:500'],
        ]);

        if (! TeamIssue::linksRk()) {
            unset($data['performance_plan_id']);

            return $data;
        }
        if (($data['performance_plan_id'] ?? null) !== null && ! $this->teamPlans($team)->whereKey($data['performance_plan_id'])->exists()) {
            throw ValidationException::withMessages(['performance_plan_id' => 'RK ini bukan milik tim yang dipilih.']);
        }

        return $data;
    }

    /** @return Builder<PerformancePlan> */
    private function teamPlans(Team $team): Builder
    {
        return PerformancePlan::query()->where(fn (Builder $q) => $q->where('team_id', $team->id)->orWhereHas('project', fn (Builder $p) => $p->where('team_id', $team->id)));
    }

    /**
     * The team's RK for the form: "RK · Projek". kipApp keeps several copies of one RK, each with its own row in the
     * monthly recap, so a label that repeats carries the copy's number to tell them apart.
     *
     * @return Collection<int, array{value: int, label: string}>
     */
    private function rkOptions(Team $team): Collection
    {
        $options = $this->teamPlans($team)->with('project:id,name')->orderBy('description')->orderBy('id')->get(['id', 'description', 'project_id'])
            ->map(fn (PerformancePlan $p) => ['value' => $p->id, 'label' => trim($p->description).($p->project ? ' · '.$p->project->name : '')]);
        $repeats = $options->countBy('label')->filter(fn (int $n) => $n > 1);

        return $options->map(fn (array $o) => $repeats->has($o['label']) ? ['value' => $o['value'], 'label' => $o['label'].' (#'.$o['value'].')'] : $o)->values();
    }
}
