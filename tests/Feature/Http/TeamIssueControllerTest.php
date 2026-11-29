<?php

use App\Models\Employee;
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
