import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import RecapPeriodTable from '@/Components/Kinetik/RecapPeriodTable.vue';
import type { PeriodRow } from '@/types';

const rows = [
    { key: 1, label: 'Januari', activities: 4, written: 4, locked: 0 },
    { key: 2, label: 'Februari', activities: 4, written: 2, locked: 0 },
] as PeriodRow[];

describe('RecapPeriodTable', () => {
    it('hides the sent column and calls a month done once every capaian is filled', () => {
        const w = mount(RecapPeriodTable, { props: { rows, periodLabel: 'Bulan', writtenLabel: 'Capaian terisi', lockedLabel: '', doneStatus: 'Capaian lengkap' } });
        expect(w.findAll('th').map((t) => t.text())).toEqual(['Bulan', 'Kegiatan', 'Capaian terisi', 'Status']);
        expect(w.findAll('tbody tr').map((r) => r.findAll('td').at(-1)!.text())).toEqual(['Capaian lengkap', 'Sedang ditulis']);
    });

    it('keeps the sent column when it has a label', () => {
        const w = mount(RecapPeriodTable, { props: { rows, periodLabel: 'Bulan', writtenLabel: 'Capaian terisi', lockedLabel: 'Terkirim ke atasan' } });
        expect(w.findAll('th').map((t) => t.text())).toContain('Terkirim ke atasan');
    });
});
