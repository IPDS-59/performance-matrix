import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import RkKegiatanDialog from '@/Components/Kinetik/RkKegiatanDialog.vue';
import type { RkEntryKegiatan, RkPanel } from '@/types';

const k = (id: number, description: string, target: number | null, capaian: number | null): RkEntryKegiatan => ({
    id, description, date_start: '2026-11-04', date_end: '2026-11-05', from_note: false, lines: [description], target, capaian, unit: 'kegiatan',
});
const panel: RkPanel = {
    performance_plan_id: 1, rk_description: 'Pengelolaan PES', project_id: 1, project_name: 'PES SE2026', pic_employee_id: null, entry_count: 4,
    recaps: [], default_unit: null, weeks: [], issues: [],
    entries: [
        { employee_id: 1, name: 'Bayu', lines: [], items: 2, kegiatan: [k(11, 'Supervisi Donggala', 2, 2), k(12, 'Laporan supervisi', 2, 1)] },
        { employee_id: 2, name: 'Jihan', lines: [], items: 1, kegiatan: [k(21, 'Web monitoring', 1, null)] },
        { employee_id: 3, name: 'Syafrizal', lines: [], items: 1, kegiatan: [k(31, 'Supervisi lapangan', 4, 3)] },
    ],
};

/** The dialog renders into a portal on the body; read the table from there. */
const open = () => mount(RkKegiatanDialog, { props: { panel, periodLabel: 'November 2026' }, attachTo: document.body });
const kegiatan = () => [...document.querySelectorAll('tbody tr')].map(tr => tr.querySelector('td:nth-last-child(5)')!.textContent!.trim());
const members = () => [...document.querySelectorAll('tbody td[rowspan]')].map(td => [td.textContent!.trim(), td.getAttribute('rowspan')]);
const sortButton = () => document.querySelector<HTMLButtonElement>('th[aria-sort] button')!;

describe('RkKegiatanDialog', () => {
    it('lists the kegiatan in member order with the member name spanning their rows', async () => {
        const w = open();
        await w.vm.$nextTick();

        expect(kegiatan()).toEqual(['Supervisi Donggala', 'Laporan supervisi', 'Web monitoring', 'Supervisi lapangan']);
        expect(members()).toEqual([['Bayu', '2'], ['Jihan', '1'], ['Syafrizal', '1']]);
        expect(document.body.textContent).toContain('Belum diisi');
        w.unmount();
    });

    it('sorts by capaian: highest first, then lowest first with no realisasi on top, then back to member order', async () => {
        const w = open();
        await w.vm.$nextTick();

        sortButton().click();
        await w.vm.$nextTick();
        expect(kegiatan()).toEqual(['Supervisi Donggala', 'Supervisi lapangan', 'Laporan supervisi', 'Web monitoring']);
        expect(members().map(([name]) => name)).toEqual(['Bayu', 'Syafrizal', 'Bayu', 'Jihan']);
        expect(document.querySelector('th[aria-sort]')!.getAttribute('aria-sort')).toBe('descending');

        sortButton().click();
        await w.vm.$nextTick();
        expect(kegiatan()).toEqual(['Web monitoring', 'Laporan supervisi', 'Supervisi lapangan', 'Supervisi Donggala']);

        sortButton().click();
        await w.vm.$nextTick();
        expect(kegiatan()).toEqual(['Supervisi Donggala', 'Laporan supervisi', 'Web monitoring', 'Supervisi lapangan']);
        w.unmount();
    });
});
