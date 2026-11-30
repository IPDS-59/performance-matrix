<?php

use App\Models\Employee;
use App\Models\PerformancePlan;
use App\Models\RkRecap;
use App\Models\Team;
use App\Models\TeamIssue;

function issuePayload(array $over = []): array
{
    return array_merge(['year' => 2026, 'month' => 10, 'issue' => 'Data responden terlambat', 'status' => 'open'], $over);
}

function pjAndTeam(): array
{
    $user = staffUser();
    $employee = Employee::factory()->create(['user_id' => $user->id]);
    $team = Team::factory()->create(['leader_id' => $employee->id]);
    $employee->teams()->attach($team->id, ['role' => 'leader', 'is_primary' => true]);

    return [$user, $employee, $team];
}

it('lets the PJ add a kendala to the team', function () {
    [$user, $employee, $team] = pjAndTeam();

    $this->actingAs($user)->post(route('team-issues.store'), issuePayload(['team_id' => $team->id, 'pic' => 'Budi']))->assertRedirect();

    $this->assertDatabaseHas('team_issues', ['team_id' => $team->id, 'month' => 10, 'pic' => 'Budi', 'created_by' => $employee->id]);
});

it('refuses a plain member, the head and a PJ of another team', function () {
    [$pjUser, , $team] = pjAndTeam();

    $member = staffUser();
    $memberEmployee = Employee::factory()->create(['user_id' => $member->id]);
    $memberEmployee->teams()->attach($team->id, ['role' => 'member', 'is_primary' => true]);
    $this->actingAs($member)->post(route('team-issues.store'), issuePayload(['team_id' => $team->id]))->assertForbidden();

    [$otherPj] = pjAndTeam();
    $this->actingAs($otherPj)->post(route('team-issues.store'), issuePayload(['team_id' => $team->id]))->assertForbidden();

    $this->actingAs(headUser())->post(route('team-issues.store'), issuePayload(['team_id' => $team->id]))->assertForbidden();

    expect(TeamIssue::count())->toBe(0);
});

it('lets only the PJ edit and delete a kendala', function () {
    [$pjUser, , $team] = pjAndTeam();
    $issue = TeamIssue::factory()->create(['team_id' => $team->id]);
    [$otherPj] = pjAndTeam();

    $this->actingAs($otherPj)->put(route('team-issues.update', $issue), issuePayload())->assertForbidden();
    $this->actingAs($otherPj)->delete(route('team-issues.destroy', $issue))->assertForbidden();

    $this->actingAs($pjUser)->put(route('team-issues.update', $issue), issuePayload(['issue' => 'Sudah diperbaiki', 'status' => 'done']))->assertRedirect();
    expect($issue->fresh())->issue->toBe('Sudah diperbaiki')->status->toBe('done');

    $this->actingAs($pjUser)->delete(route('team-issues.destroy', $issue))->assertRedirect();
    expect(TeamIssue::count())->toBe(0);
});

it('validates the month, the status and the link', function () {
    [$user, , $team] = pjAndTeam();

    $this->actingAs($user)->post(route('team-issues.store'), issuePayload(['team_id' => $team->id, 'month' => 13, 'status' => 'x', 'evidence_url' => 'bukan-url', 'issue' => '']))
        ->assertSessionHasErrors(['month', 'status', 'evidence_url', 'issue']);
});

it('shows the quarter of the selected team, read-only for a member', function () {
    [$pjUser, , $team] = pjAndTeam();
    TeamIssue::factory()->create(['team_id' => $team->id, 'year' => 2026, 'month' => 7, 'issue' => 'Q3 a']);
    TeamIssue::factory()->create(['team_id' => $team->id, 'year' => 2026, 'month' => 9, 'issue' => 'Q3 b']);
    TeamIssue::factory()->create(['team_id' => $team->id, 'year' => 2026, 'month' => 10, 'issue' => 'Q4']);
    TeamIssue::factory()->create(['year' => 2026, 'month' => 8]); // another team

    $this->actingAs($pjUser)->get(route('team-issues.index', ['year' => 2026, 'quarter' => 3]))
        ->assertInertia(fn ($page) => $page->where('canManage', true)->has('issues', 2)->where('issues.0.issue', 'Q3 a')->where('quarter', 3));

    $member = staffUser();
    Employee::factory()->create(['user_id' => $member->id])->teams()->attach($team->id, ['role' => 'member', 'is_primary' => true]);
    $this->actingAs($member)->get(route('team-issues.index', ['year' => 2026, 'quarter' => 3]))
        ->assertInertia(fn ($page) => $page->where('canManage', false)->has('issues', 2));
});

// ---------------------------------------------------------------------------
// A kendala tied to one RK shows on that RK's row of the monthly recap (asked 2026-11-30)
// ---------------------------------------------------------------------------

it('ties a kendala to an RK of the team, and refuses an RK of another team', function () {
    [$user, , $team] = pjAndTeam();
    $plan = PerformancePlan::factory()->create(['project_id' => null, 'team_id' => $team->id, 'description' => 'RK PES']);
    $other = PerformancePlan::factory()->create(['project_id' => null, 'team_id' => Team::factory()->create()->id]);

    $this->actingAs($user)->post(route('team-issues.store'), issuePayload(['team_id' => $team->id, 'performance_plan_id' => $plan->id]))->assertRedirect();
    $this->assertDatabaseHas('team_issues', ['team_id' => $team->id, 'performance_plan_id' => $plan->id]);

    $this->actingAs($user)->post(route('team-issues.store'), issuePayload(['team_id' => $team->id, 'performance_plan_id' => $other->id]))->assertSessionHasErrors('performance_plan_id');
    // Without an RK it stays a team-wide kendala, as before.
    $this->actingAs($user)->post(route('team-issues.store'), issuePayload(['team_id' => $team->id]))->assertRedirect();
    expect(TeamIssue::whereNull('performance_plan_id')->count())->toBe(1);

    $this->actingAs($user)->get(route('team-issues.index', ['team' => $team->id, 'year' => 2026, 'quarter' => 4]))->assertInertia(fn ($page) => $page
        ->where('rkOptions.0.value', $plan->id)
        ->where('issues.0.performance_plan_id', $plan->id)
        ->where('issues.0.rk_label', 'RK PES'));
});

it('puts a kendala tied to an RK on that RK\'s row of the monthly recap, and keeps a kendala when its RK goes', function () {
    [$user, $employee, $team] = pjAndTeam();
    $plan = PerformancePlan::factory()->create(['project_id' => null, 'team_id' => $team->id, 'description' => 'RK PES']);
    RkRecap::create(['team_id' => $team->id, 'performance_plan_id' => $plan->id, 'period_type' => 'month', 'period_start' => '2026-11-01', 'paraphrase' => 'Monitoring PES', 'target' => 10, 'capaian' => 8]);
    TeamIssue::create(['team_id' => $team->id, 'performance_plan_id' => $plan->id, 'year' => 2026, 'month' => 11, 'issue' => 'SLS susah ditemui', 'solution' => 'Pendataan malam', 'follow_up' => 'Tim ACT', 'deadline' => '2026-11-30', 'status' => 'open']);
    TeamIssue::create(['team_id' => $team->id, 'year' => 2026, 'month' => 11, 'issue' => 'Kendala tim tanpa RK', 'status' => 'open']);
    TeamIssue::create(['team_id' => $team->id, 'performance_plan_id' => $plan->id, 'year' => 2026, 'month' => 10, 'issue' => 'Bulan lain', 'status' => 'open']);

    $this->actingAs($user)->get(route('team-recap.monthly', ['team' => $team->id, 'year' => 2026, 'month' => 11]))->assertInertia(fn ($page) => $page
        ->where('results.0.rows.0.pj_uraian', 'Monitoring PES')
        ->has('results.0.rows.0.issues', 1)
        ->where('results.0.rows.0.issues.0.issue', 'SLS susah ditemui')
        ->where('results.0.rows.0.issues.0.solution', 'Pendataan malam')
        ->where('results.0.rows.0.issues.0.follow_up', 'Tim ACT')
        ->where('results.0.rows.0.issues.0.deadline', '2026-11-30'));

    $plan->delete();
    expect(TeamIssue::where('issue', 'SLS susah ditemui')->value('performance_plan_id'))->toBeNull();
});
