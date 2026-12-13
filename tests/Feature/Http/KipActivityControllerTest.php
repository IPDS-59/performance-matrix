<?php

use App\Models\Employee;
use App\Models\KipActivity;
use App\Models\PerformancePlan;
use App\Models\PlanItem;
use App\Models\Team;

function pantauItem(Employee $employee, array $attrs = []): PlanItem
{
    $team = Team::factory()->create();
    $rk = PerformancePlan::factory()->create(['project_id' => null, 'team_id' => $team->id, 'description' => 'RK Pengolahan']);

    return PlanItem::create([
        'team_id' => $team->id, 'employee_id' => $employee->id, 'performance_plan_id' => $rk->id, 'status' => 'planned',
        'description' => 'Kegiatan', 'date_start' => '2026-11-09', 'date_end' => '2026-11-09', ...$attrs,
    ]);
}

it('shows a person their own Kinetik kegiatan and whether each is in kipApp, failed or only in Kinetik', function () {
    $staff = staffUser();
    $employee = Employee::factory()->create(['user_id' => $staff->id]);
    pantauItem($employee, ['description' => 'Sudah di kipApp', 'status' => 'done', 'kip_external_id' => 'k-1', 'kip_sent_at' => '2026-11-12 08:00:00']);
    pantauItem($employee, ['description' => 'Belum dikirim']);
    pantauItem($employee, ['description' => 'Ditolak kipApp', 'push_error' => 'SKP terkunci']);
    pantauItem($employee, ['description' => 'Dibatalkan', 'status' => 'cancelled']);
    pantauItem(Employee::factory()->create(), ['description' => 'Kegiatan orang lain']);

    $rows = fn (array $query = []) => collect($this->actingAs($staff)->get(route('kip-activities.index', $query))->viewData('page')['props']['activities']['data'])
        ->mapWithKeys(fn ($r) => [$r['description'] => [$r['kip'], $r['push_error'], $r['sent_at']]])->all();

    expect($rows())->toEqual([
        'Sudah di kipApp' => ['in_kipapp', null, '2026-11-12'],
        'Belum dikirim' => ['kinetik_only', null, null],
        'Ditolak kipApp' => ['failed', 'SKP terkunci', null],
    ])
        ->and(array_keys($rows(['status' => 'kinetik_only'])))->toEqualCanonicalizing(['Belum dikirim', 'Ditolak kipApp'])
        ->and(array_keys($rows(['status' => 'failed'])))->toBe(['Ditolak kipApp'])
        ->and(array_keys($rows(['status' => 'in_kipapp'])))->toBe(['Sudah di kipApp']);

    $this->actingAs($staff)->get(route('kip-activities.index'))
        ->assertInertia(fn ($page) => $page
            ->component('Kinetik/Activities')
            ->where('canViewAll', false)
            ->where('stats', ['total' => 3, 'in_kipapp' => 1, 'kinetik_only' => 2, 'failed' => 1])
        );
});

it('shows an empty list for a user without a linked employee', function () {
    $this->actingAs(staffUser())
        ->get(route('kip-activities.index'))
        ->assertInertia(fn ($page) => $page->has('activities.data', 0));
});

it('lists synced kegiatan for an admin', function () {
    KipActivity::factory()->count(3)->create(['sent_at' => null]);
    KipActivity::factory()->create(['sent_at' => '2026-10-01']);

    $this->actingAs(adminUser())
        ->get(route('kip-activities.index'))
        ->assertInertia(fn ($page) => $page
            ->component('Kinetik/Activities')
            ->where('stats.total', 4)
            ->where('stats.sent', 1)
            ->has('activities.data', 4)
        );
});

it('filters kegiatan by sent status', function () {
    KipActivity::factory()->count(2)->create(['sent_at' => null]);
    KipActivity::factory()->create(['sent_at' => '2026-10-01']);

    $this->actingAs(adminUser())
        ->get(route('kip-activities.index', ['status' => 'sent']))
        ->assertInertia(fn ($page) => $page->has('activities.data', 1));
});

it('searches kegiatan by description', function () {
    KipActivity::factory()->create(['description' => 'Monitoring Press Release']);
    KipActivity::factory()->create(['description' => 'Rapat koordinasi']);

    $this->actingAs(adminUser())
        ->get(route('kip-activities.index', ['q' => 'Press']))
        ->assertInertia(fn ($page) => $page->has('activities.data', 1));
});

it('filters activities by week, month or quarter, counting multi-week activities', function () {
    $user = adminUser();
    $employee = Employee::factory()->create();
    $make = fn (string $from, string $to) => KipActivity::factory()->create(['employee_id' => $employee->id, 'activity_date_start' => $from, 'activity_date_end' => $to]);
    $quarterly = $make('2026-07-01', '2026-09-30');
    $august = $make('2026-08-12', '2026-08-12');
    $june = $make('2026-06-15', '2026-06-15');

    $ids = fn (array $query) => collect($this->actingAs($user)->get(route('kip-activities.index', $query))->viewData('page')['props']['activities']['data'])->pluck('id')->sort()->values()->all();

    expect($ids(['period' => 'week', 'date' => '2026-08-12']))->toBe(collect([$quarterly->id, $august->id])->sort()->values()->all())
        ->and($ids(['period' => 'month', 'date' => '2026-06-01']))->toBe([$june->id])
        ->and($ids(['period' => 'quarter', 'date' => '2026-08-01']))->toBe(collect([$quarterly->id, $august->id])->sort()->values()->all())
        ->and(count($ids([])))->toBe(3);
});
