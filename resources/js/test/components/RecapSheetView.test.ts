import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import RecapSheetView from '@/Components/Kinetik/RecapSheetView.vue';
import type { RecapExport, RecapRow } from '@/types';

const entry = (position: number, paraphrase: string, target: number, capaian: number, achievement: number) => ({ position, paraphrase, target, target_unit: null, capaian, achievement });
const row = (o: Partial<RecapRow>): RecapRow => ({ row_key: '1:1', performance_plan_id: 1, project_id: 1, rk_description: 'RK', target: 0, realization: 0, achievement: null, is_overridden: false, contributors: [], ...o } as RecapRow);

const data: RecapExport = {
    period_type: 'month',
    week_start: null,
    teams: [{
        team_name: 'MTI',
        segments: [{ project_id: 1, project_name: 'SE2026', rows: [
            row({ performance_plan_id: 1, rk_description: 'RK Distribusi', entries: [entry(1, 'Matching SBR', 10934, 10394, 95.06), entry(2, 'Cleaning SBR', 80084, 19964, 24.93)] }),
            row({ performance_plan_id: 2, row_key: '2:1', rk_description: 'RK Peta', entries: [entry(1, 'Peta', 3, 2, 66.67)] }),
        ] }],
        evidences: {},
    }],
};
const COLUMNS = ['Rencana Kinerja', 'Uraian', 'Target', 'Realisasi', 'Capaian Kinerja (%)'];

describe('RecapSheetView', () => {
    it('sorts by capaian, high then low then back to RK order, repeating the RK on every sorted row', async () => {
        const w = mount(RecapSheetView, { props: { data, columns: COLUMNS } });
        const uraian = () => w.findAll('tbody tr').map(tr => tr.findAll('td').map(td => td.text()).find(t => /SBR|Peta/.test(t) && !t.startsWith('RK')));
        const button = w.get('th[aria-sort] button');

        expect(uraian()).toEqual(['Matching SBR', 'Cleaning SBR', 'Peta']);
        expect(w.findAll('td[rowspan="2"]')).toHaveLength(1);

        await button.trigger('click');
        expect(w.get('th[aria-sort]').attributes('aria-sort')).toBe('descending');
        expect(uraian()).toEqual(['Matching SBR', 'Peta', 'Cleaning SBR']);
        expect(w.findAll('tbody tr').map(tr => tr.find('td').text())).toEqual(['RK Distribusi', 'RK Peta', 'RK Distribusi']);
        expect(w.findAll('td[rowspan="2"]')).toHaveLength(0);

        await button.trigger('click');
        expect(uraian()).toEqual(['Cleaning SBR', 'Peta', 'Matching SBR']);

        // A sorted row still opens its own RK.
        await w.findAll('tbody tr')[0].trigger('click');
        expect(w.emitted('open-row')?.[0]?.[0]).toMatchObject({ row: { performance_plan_id: 1 } });

        await button.trigger('click');
        expect(uraian()).toEqual(['Matching SBR', 'Cleaning SBR', 'Peta']);
    });
});
