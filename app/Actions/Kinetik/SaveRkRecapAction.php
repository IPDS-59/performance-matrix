<?php

namespace App\Actions\Kinetik;

use App\Models\Employee;
use App\Models\RkRecap;
use App\Models\TeamIssue;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The PJ (or the RK's PIC) saves the paraphrase entries of one RK for a week or month: each with its own text,
 * target, satuan and capaian. The list replaces what was there; an entry with no text and no numbers is dropped.
 */
class SaveRkRecapAction
{
    /**
     * @param  array{team_id: int, performance_plan_id: int, period_type: string, period_start: string}  $data
     * @param  list<array{paraphrase?: ?string, target?: mixed, target_unit?: ?string, capaian?: mixed}>  $entries
     */
    public function save(Employee $actor, array $data, array $entries): void
    {
        $key = $this->key($data);
        $clean = collect($entries)
            ->map(fn (array $e) => [
                'paraphrase' => filled($e['paraphrase'] ?? null) ? trim($e['paraphrase']) : null,
                'target' => $e['target'] ?? null,
                'target_unit' => filled($e['target_unit'] ?? null) ? trim($e['target_unit']) : null,
                'capaian' => $e['capaian'] ?? null,
            ])
            ->filter(fn (array $e) => $e['paraphrase'] !== null || $e['target'] !== null || $e['capaian'] !== null)
            ->values();

        // Before the release's migration an RK keeps one paraphrase: the first entry.
        if (! RkRecap::hasPositions()) {
            $clean = $clean->take(1);
        }

        DB::transaction(function () use ($actor, $key, $clean) {
            $existing = RkRecap::forPeriod($key['team_id'], $key['period_type'], $key['period_start'])
                ->where('performance_plan_id', $key['performance_plan_id'])->inOrder()->get()->values();

            foreach ($clean as $i => $values) {
                $recap = $existing->get($i) ?? new RkRecap($key);
                $recap->fill([...$values, 'created_by' => $recap->created_by ?? $actor->id]);
                if (RkRecap::hasPositions()) {
                    $recap->position = $i + 1;
                }
                $recap->save();
            }
            $existing->slice($clean->count())->each->delete();
        });
    }

    /**
     * The month's kendala of one RK, written next to its paraphrase (they were a page of their own, "Kendala Bulanan",
     * until 2026-12-15). The list replaces what was there in order; a row keeps its status, PIC and link, which the form
     * no longer shows. A row with no permasalahan is dropped.
     *
     * @param  array{team_id: int, performance_plan_id: int, period_type: string, period_start: string}  $data
     * @param  list<array{issue?: ?string, solution?: ?string, follow_up?: ?string, deadline?: ?string}>  $issues
     */
    public function saveIssues(Employee $actor, array $data, array $issues): void
    {
        $month = Carbon::parse($data['period_start']);
        $clean = collect($issues)
            ->map(fn (array $i) => [
                'issue' => filled($i['issue'] ?? null) ? trim($i['issue']) : null,
                'solution' => filled($i['solution'] ?? null) ? trim($i['solution']) : null,
                'follow_up' => filled($i['follow_up'] ?? null) ? trim($i['follow_up']) : null,
                'deadline' => $i['deadline'] ?? null,
            ])
            ->filter(fn (array $i) => $i['issue'] !== null)
            ->values();

        DB::transaction(function () use ($actor, $data, $month, $clean) {
            $key = ['team_id' => (int) $data['team_id'], 'performance_plan_id' => (int) $data['performance_plan_id'], 'year' => $month->year, 'month' => $month->month];
            $existing = TeamIssue::where($key)->orderBy('id')->get()->values();

            foreach ($clean as $i => $values) {
                $issue = $existing->get($i) ?? new TeamIssue([...$key, 'created_by' => $actor->id]);
                $issue->fill($values)->save();
            }
            $existing->slice($clean->count())->each->delete();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{team_id: int, performance_plan_id: int, period_type: string, period_start: string}
     */
    private function key(array $data): array
    {
        $start = Carbon::parse($data['period_start']);

        return [
            'team_id' => (int) $data['team_id'],
            'performance_plan_id' => (int) $data['performance_plan_id'],
            'period_type' => $data['period_type'],
            'period_start' => ($data['period_type'] === 'week' ? $start->startOfWeek(Carbon::MONDAY) : $start->startOfMonth())->toDateString(),
        ];
    }
}
