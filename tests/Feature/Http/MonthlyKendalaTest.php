<?php

use App\Models\Employee;
use App\Models\PerformancePlan;
use App\Models\PlanItem;
use App\Models\RecapOverride;
use App\Models\RkRecap;
use App\Models\Team;
use App\Models\TeamIssue;

// The kendala of an RK are written with its monthly paraphrase (the "Kendala Bulanan" page was merged into Rekap Bulanan).

function kendalaPj(): array
{
    $user = staffUser();
    $employee = Employee::factory()->create(['user_id' => $user->id]);
    $team = Team::factory()->create(['leader_id' => $employee->id]);
    $employee->teams()->attach($team->id, ['role' => 'leader', 'is_primary' => true]);
    $plan = PerformancePlan::factory()->create(['project_id' => null, 'team_id' => $team->id, 'description' => 'RK PES']);

    return [$user, $employee, $team, $plan];
}

function monthPayload(Team $team, PerformancePlan $plan, array $issues): array
{
    return ['team_id' => $team->id, 'performance_plan_id' => $plan->id, 'period_type' => 'month', 'period_start' => '2026-11-01',
        'entries' => [['paraphrase' => 'Monitoring PES', 'target' => 10, 'capaian' => 8]], 'issues' => $issues];
}

it('saves the kendala of an RK with its monthly paraphrase, replacing the list in order', function () {
    [$user, $employee, $team, $plan] = kendalaPj();
    // A row from the old page keeps the status, PIC and link the form no longer shows.
    TeamIssue::create(['team_id' => $team->id, 'performance_plan_id' => $plan->id, 'year' => 2026, 'month' => 11, 'issue' => 'Lama', 'status' => 'in_progress', 'pic' => 'Budi']);

    $this->actingAs($user)->post(route('team-recap.rk.store'), monthPayload($team, $plan, [
        ['issue' => 'SLS susah ditemui', 'solution' => 'Pendataan malam', 'follow_up' => 'Tim ACT', 'deadline' => '2026-11-30'],
        ['issue' => 'Peta belum lengkap', 'solution' => null, 'follow_up' => null, 'deadline' => null],
        ['issue' => null, 'solution' => null, 'follow_up' => null, 'deadline' => null],
    ]))->assertSessionHas('success');

    $issues = TeamIssue::orderBy('id')->get();
    expect($issues)->toHaveCount(2)
        ->and($issues[0])->issue->toBe('SLS susah ditemui')->status->toBe('in_progress')->pic->toBe('Budi')
        ->and($issues[0]->deadline->toDateString())->toBe('2026-11-30')
        ->and($issues[1])->issue->toBe('Peta belum lengkap')->status->toBe('open')->created_by->toBe($employee->id);
    expect(RkRecap::sole()->paraphrase)->toBe('Monitoring PES');

    $this->actingAs($user)->post(route('team-recap.rk.store'), monthPayload($team, $plan, []))->assertSessionHas('success');
    expect(TeamIssue::count())->toBe(0);
});

it('leaves the kendala alone when a save sends none, and asks for the permasalahan of a solusi', function () {
    [$user, , $team, $plan] = kendalaPj();
    TeamIssue::create(['team_id' => $team->id, 'performance_plan_id' => $plan->id, 'year' => 2026, 'month' => 11, 'issue' => 'Tetap', 'status' => 'open']);

    $payload = monthPayload($team, $plan, []);
    unset($payload['issues']);
    $this->actingAs($user)->post(route('team-recap.rk.store'), $payload)->assertSessionHas('success');
    expect(TeamIssue::sole()->issue)->toBe('Tetap');

    $this->actingAs($user)->post(route('team-recap.rk.store'), monthPayload($team, $plan, [['issue' => null, 'solution' => 'Tanpa masalah']]))
        ->assertSessionHasErrors('issues.0.issue');
    $this->actingAs($user)->post(route('team-recap.rk.store'), [...monthPayload($team, $plan, [['issue' => 'x']]), 'period_type' => 'week'])
        ->assertSessionHasErrors('issues');
    expect(TeamIssue::sole()->issue)->toBe('Tetap');
});

it('refuses the kendala of a plain member', function () {
    [, , $team, $plan] = kendalaPj();
    $member = staffUser();
    Employee::factory()->create(['user_id' => $member->id])->teams()->attach($team->id, ['role' => 'member', 'is_primary' => true]);

    $this->actingAs($member)->post(route('team-recap.rk.store'), monthPayload($team, $plan, [['issue' => 'x']]))->assertForbidden();
    expect(TeamIssue::count())->toBe(0);
});

it('shows the kendala in the RK panel and on the RK\'s row of the month', function () {
    [$user, , $team, $plan] = kendalaPj();
    RkRecap::create(['team_id' => $team->id, 'performance_plan_id' => $plan->id, 'period_type' => 'month', 'period_start' => '2026-11-01', 'paraphrase' => 'Monitoring PES', 'target' => 10, 'capaian' => 8]);
    TeamIssue::create(['team_id' => $team->id, 'performance_plan_id' => $plan->id, 'year' => 2026, 'month' => 11, 'issue' => 'SLS susah ditemui', 'solution' => 'Pendataan malam', 'follow_up' => 'Tim ACT', 'deadline' => '2026-11-30', 'status' => 'open']);
    TeamIssue::create(['team_id' => $team->id, 'performance_plan_id' => $plan->id, 'year' => 2026, 'month' => 10, 'issue' => 'Bulan lain', 'status' => 'open']);

    $this->actingAs($user)->get(route('team-recap.monthly', ['team' => $team->id, 'year' => 2026, 'month' => 11]))->assertInertia(fn ($page) => $page
        ->has('panels.0.issues', 1)
        ->where('panels.0.issues.0.issue', 'SLS susah ditemui')
        ->where('results.0.rows.0.issues.0.solution', 'Pendataan malam')
        ->where('results.0.rows.0.issues.0.deadline', '2026-11-30'));

    $plan->delete();
    expect(TeamIssue::where('issue', 'SLS susah ditemui')->value('performance_plan_id'))->toBeNull();
});

it('builds the quarter\'s kendala, solusi and RTL from its months until the PJ writes the quarter\'s own', function () {
    [$user, $employee, $team, $plan] = kendalaPj();
    PlanItem::create(['team_id' => $team->id, 'employee_id' => $employee->id, 'performance_plan_id' => $plan->id, 'description' => 'Monitoring', 'date_start' => '2026-10-05', 'date_end' => '2026-10-06', 'target' => 1, 'capaian' => 1, 'progress' => 100]);
    TeamIssue::create(['team_id' => $team->id, 'performance_plan_id' => $plan->id, 'year' => 2026, 'month' => 10, 'issue' => 'SLS susah ditemui', 'solution' => 'Pendataan malam', 'deadline' => '2026-10-31', 'status' => 'open']);
    TeamIssue::create(['team_id' => $team->id, 'performance_plan_id' => $plan->id, 'year' => 2026, 'month' => 11, 'issue' => 'Peta belum lengkap', 'follow_up' => 'Minta peta ke pusat', 'deadline' => '2026-12-04', 'status' => 'open']);
    TeamIssue::create(['team_id' => $team->id, 'performance_plan_id' => $plan->id, 'year' => 2026, 'month' => 7, 'issue' => 'Triwulan lain', 'status' => 'open']);

    $quarter = fn () => $this->actingAs($user)->get(route('team-recap.quarterly', ['team' => $team->id, 'year' => 2026, 'quarter' => 4]));
    $quarter()->assertInertia(fn ($page) => $page
        ->where('segments.0.rows.0.obstacle', "Okt: SLS susah ditemui\nNov: Peta belum lengkap")
        ->where('segments.0.rows.0.solution', 'Okt: Pendataan malam')
        ->where('segments.0.rows.0.follow_up_plan', 'Nov: Minta peta ke pusat')
        ->where('segments.0.rows.0.follow_up_deadline', '2026-12-04'));

    RecapOverride::create(['team_id' => $team->id, 'performance_plan_id' => $plan->id, 'project_id' => null, 'period_type' => 'quarter', 'period_year' => 2026, 'period_quarter' => 4, 'obstacle' => 'Ringkasan PJ']);
    $quarter()->assertInertia(fn ($page) => $page
        ->where('segments.0.rows.0.obstacle', 'Ringkasan PJ')
        ->where('segments.0.rows.0.solution', 'Okt: Pendataan malam'));
});
