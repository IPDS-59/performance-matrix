import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import MeetingResultTable from '@/Components/Kinetik/MeetingResultTable.vue';
import type { RecapRow, RecapSegment } from '@/types';

const row = (key: string, rk: string, over: Partial<RecapRow> = {}): RecapRow => ({
    row_key: key, performance_plan_id: 1, project_id: 1, rk_description: rk, target: 2, realization: 2, achievement: 100, target_unit: null,
    contributors: [], is_overridden: false, obstacle: null, solution: null, follow_up_plan: null, ...over,
} as RecapRow);

describe('MeetingResultTable', () => {
    it('shows a member only the RKs the PJ wrote about, numbered from one', () => {
        const segments: RecapSegment[] = [{ project_id: 1, project_name: 'Jaringan', rows: [
            row('1:1', 'RK kosong'),
            row('2:1', 'RK dengan uraian', { pj_uraian: 'Monitoring rekrutmen mitra' }),
            row('3:1', 'RK dengan entri', { entries: [{ position: 1, paraphrase: 'Uji kompetensi lancar', target: 1, capaian: 1, target_unit: 'kegiatan', achievement: 100 }] as RecapRow['entries'] }),
            row('4:1', 'RK spasi saja', { pj_uraian: '  ' }),
        ] }];

        const text = mount(MeetingResultTable, { props: { title: 'Hasil rapat bulanan', segments } }).text();

        expect(text).not.toContain('RK kosong');
        expect(text).not.toContain('RK spasi saja');
        expect(text).not.toContain('Belum ditulis PJ');
        expect(text).toContain('RK dengan uraian');
        expect(text).toContain('RK dengan entri');
        const numbers = mount(MeetingResultTable, { props: { title: 'x', segments } }).findAll('tbody tr td:first-child').map(td => td.text());
        expect(numbers).toEqual(['1', '2']);
    });

    it('says the PJ has not written anything yet when no RK has a result', () => {
        const segments: RecapSegment[] = [{ project_id: 1, project_name: 'Jaringan', rows: [row('1:1', 'RK kosong')] }];

        expect(mount(MeetingResultTable, { props: { title: 'x', segments } }).text()).toContain('PJ belum menulis hasil rapat untuk periode ini.');
    });
});
