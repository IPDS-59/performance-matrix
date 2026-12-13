<?php

namespace App\Http\Controllers;

use App\Kinetik\PlanStage;
use App\Kinetik\PlanStatus;
use App\Models\KipActivity;
use App\Models\PlanItem;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class KipActivityController extends Controller
{
    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('q', ''));
        $status = $request->query('status', 'all'); // all | sent | unsent (sent to the atasan in kipApp)

        // Period filter: a week, month or quarter around an anchor date. An
        // activity counts when it runs during the period.
        $period = in_array($request->query('period'), ['week', 'month', 'quarter'], true) ? $request->query('period') : 'all';
        $anchor = rescue(fn () => Carbon::parse((string) $request->query('date', now()->toDateString())), now(), false);
        [$from, $to] = match ($period) {
            'week' => [$anchor->copy()->startOfWeek(Carbon::MONDAY), $anchor->copy()->endOfWeek(Carbon::SUNDAY)],
            'month' => [$anchor->copy()->startOfMonth(), $anchor->copy()->endOfMonth()],
            'quarter' => [$anchor->copy()->firstOfQuarter(), $anchor->copy()->lastOfQuarter()],
            default => [null, null],
        };
        $inPeriod = fn (Builder $q) => $q->when($from, fn (Builder $q) => $q->duringWeek($from->toDateString(), $to->toDateString()));

        // Admins (kipApp managers) see every employee's kipApp activities.
        $canViewAll = $request->user()->can('manage-kip-integration');
        $ownEmployeeId = $request->user()->employee?->id;
        $filters = ['q' => $search, 'status' => $status, 'period' => $period, 'date' => $anchor->toDateString(), 'from' => $from?->toDateString(), 'to' => $to?->toDateString()];

        // Pantau Kegiatan: the person's own Kinetik kegiatan and whether each is in kipApp. Admins keep the kipApp mirror.
        if (! $canViewAll) {
            return $this->own($ownEmployeeId, $search, $filters, $from, $to);
        }

        $activities = KipActivity::query()
            ->with('employee:id,name,display_name,nip_lama')
            ->tap($inPeriod)
            ->when($search !== '', function (Builder $query) use ($search) {
                $query->where(function (Builder $q) use ($search) {
                    $q->where('description', 'like', "%{$search}%")
                        ->orWhere('rk_name', 'like', "%{$search}%")
                        ->orWhere('nip_lama', 'like', "%{$search}%")
                        ->orWhereHas('employee', fn (Builder $e) => $e->where('name', 'like', "%{$search}%"));
                });
            })
            ->when($status === 'sent', fn (Builder $q) => $q->whereNotNull('sent_at'))
            ->when($status === 'unsent', fn (Builder $q) => $q->whereNull('sent_at'))
            ->orderByDesc('activity_date_start')
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (KipActivity $a) => [
                'id' => $a->id,
                'employee_name' => $a->employee?->display_name ?? $a->employee?->name ?? '—',
                'nip_lama' => $a->nip_lama,
                'description' => $a->description,
                'rk_name' => $a->rk_name,
                'date_start' => $a->activity_date_start?->toDateString(),
                'date_end' => $a->activity_date_end?->toDateString(),
                'progress' => $a->progress,
                'evidence_url' => $a->evidence_url,
                'is_sent' => $a->sent_at !== null,
            ]);

        $scopeQuery = fn () => KipActivity::query()->tap($inPeriod);

        return Inertia::render('Kinetik/Activities', [
            'activities' => $activities,
            'filters' => $filters,
            'stats' => [
                'total' => $scopeQuery()->count(),
                'sent' => $scopeQuery()->whereNotNull('sent_at')->count(),
            ],
            'canViewAll' => $canViewAll,
        ]);
    }

    /**
     * One person's kegiatan with where each stands against kipApp: in kipApp (PlanStage past planned), only in Kinetik,
     * or tried and refused (push_error kept). Whether it went to the atasan stays as a column, not a filter.
     *
     * @param  array<string, mixed>  $filters
     */
    private function own(?int $employeeId, string $search, array $filters, ?Carbon $from, ?Carbon $to): Response
    {
        $kip = in_array($filters['status'], ['in_kipapp', 'kinetik_only', 'failed'], true) ? $filters['status'] : 'all';
        $inKipApp = fn (Builder $q) => $q->where(fn (Builder $w) => $w->whereNotNull('kip_external_id')
            ->orWhereIn('status', [PlanStatus::Pushed->value, PlanStatus::InProgress->value, PlanStatus::Done->value]));
        $onlyHere = fn (Builder $q) => $q->whereNull('kip_external_id')->where('status', PlanStatus::Planned->value);
        $scope = fn () => PlanItem::query()->where('employee_id', $employeeId)->where('status', '!=', PlanStatus::Cancelled->value)
            ->when($from, fn (Builder $q) => $q->duringWeek($from->toDateString(), $to->toDateString()));

        $items = $scope()->with('performancePlan:id,description')
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('description', 'like', "%{$search}%")
                ->orWhereHas('performancePlan', fn (Builder $p) => $p->where('description', 'like', "%{$search}%"))))
            ->when($kip === 'in_kipapp', $inKipApp)
            ->when($kip === 'kinetik_only', $onlyHere)
            ->when($kip === 'failed', fn (Builder $q) => $onlyHere($q)->whereNotNull('push_error'))
            ->orderByDesc('date_start')->orderByDesc('id')
            ->paginate(25)->withQueryString()
            ->through(function (PlanItem $p) {
                $here = $p->stage() === PlanStage::Planned;

                return [
                    'id' => $p->id,
                    'date_start' => substr((string) $p->date_start, 0, 10),
                    'description' => $p->description,
                    'rk_name' => $p->performancePlan?->description,
                    'progress' => (int) $p->progress,
                    'evidence_url' => $p->evidence_url,
                    'kip' => $here ? ($p->push_error ? 'failed' : 'kinetik_only') : 'in_kipapp',
                    'push_error' => $here ? $p->push_error : null,
                    'sent_at' => $p->kip_sent_at?->toDateString(),
                ];
            });

        return Inertia::render('Kinetik/Activities', [
            'activities' => $items,
            'filters' => [...$filters, 'status' => $kip],
            'stats' => [
                'total' => $scope()->count(),
                'in_kipapp' => $scope()->tap($inKipApp)->count(),
                'kinetik_only' => $scope()->tap($onlyHere)->count(),
                'failed' => $scope()->tap($onlyHere)->whereNotNull('push_error')->count(),
            ],
            'canViewAll' => false,
        ]);
    }
}
