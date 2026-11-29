<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesTeams;
use App\Models\Team;
use App\Models\TeamIssue;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Kendala Bulanan": the problems of a team, month by month, for the quarter's analysis (the kendala, solusi, RTL,
 * PIC and batas waktu columns of the TW worksheet). Everyone who can see the team reads it; only its PJ writes.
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

        $issues = $team === null ? [] : TeamIssue::where('team_id', $team->id)->where('year', $year)
            ->whereBetween('month', [$quarter * 3 - 2, $quarter * 3])->orderBy('month')->orderBy('id')->get()
            ->map(fn (TeamIssue $i) => [
                'id' => $i->id,
                'month' => $i->month,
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
            'canManage' => $team !== null && $employee !== null && $this->isPj($employee, $team->id),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $team = Team::findOrFail($request->validate(['team_id' => ['required', 'integer']])['team_id']);
        $this->authorizePj($request, $team->id);

        TeamIssue::create($data + ['team_id' => $team->id, 'created_by' => $request->user()->employee->id]);

        return back()->with('success', 'Kendala disimpan.');
    }

    public function update(Request $request, TeamIssue $issue): RedirectResponse
    {
        $this->authorizePj($request, $issue->team_id);
        $issue->update($this->validated($request));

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
    private function validated(Request $request): array
    {
        return $request->validate([
            'year' => ['required', 'integer', 'between:2020,2099'],
            'month' => ['required', 'integer', 'between:1,12'],
            'issue' => ['required', 'string', 'max:2000'],
            'solution' => ['nullable', 'string', 'max:2000'],
            'follow_up' => ['nullable', 'string', 'max:2000'],
            'pic' => ['nullable', 'string', 'max:255'],
            'deadline' => ['nullable', 'date'],
            'status' => ['required', Rule::in(TeamIssue::STATUSES)],
            'evidence_url' => ['nullable', 'url', 'max:500'],
        ]);
    }
}
