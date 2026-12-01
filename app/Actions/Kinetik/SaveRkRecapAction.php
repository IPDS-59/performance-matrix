<?php

namespace App\Actions\Kinetik;

use App\Models\Employee;
use App\Models\RkRecap;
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
