import { describe, expect, it } from 'vitest';
import { appendSentence, entryText, filterEntries, panelState, rkPercent } from '@/composables/useRkRecap';
import type { RkEntry } from '@/types';

const entry = (id: number, name: string, lines: string[]): RkEntry => ({ employee_id: id, name, lines, items: 1, kegiatan: [{ id, description: `Kegiatan ${name}`, date_start: '2026-11-12', date_end: '2026-11-12', from_note: true, lines, target: null, capaian: null, unit: null }] });
const entries = [entry(1, 'Bayu', ['Menyusun skema tabel.']), entry(2, 'Sukma', ['Membuat halaman rekap.']), entry(3, 'Ical', ['Sinkron kegiatan.'])];

describe('filterEntries', () => {
    const base = { query: '', onlyUnread: false, person: null, read: new Set<number>() };

    it('keeps everything without a filter', () => {
        expect(filterEntries(entries, base)).toHaveLength(3);
    });

    it('searches name and sentences, ignoring case', () => {
        expect(filterEntries(entries, { ...base, query: 'HALAMAN' }).map(e => e.name)).toEqual(['Sukma']);
        expect(filterEntries(entries, { ...base, query: 'bayu' }).map(e => e.name)).toEqual(['Bayu']);
    });

    it('hides read entries when asked', () => {
        expect(filterEntries(entries, { ...base, onlyUnread: true, read: new Set([1, 3]) }).map(e => e.name)).toEqual(['Sukma']);
    });

    it('shows one person', () => {
        expect(filterEntries(entries, { ...base, person: 3 }).map(e => e.name)).toEqual(['Ical']);
    });
});

describe('appendSentence', () => {
    it('starts the paraphrase or continues it', () => {
        expect(appendSentence('', ' Satu. ')).toBe('Satu.');
        expect(appendSentence('Satu.', 'Dua.')).toBe('Satu. Dua.');
    });
});

describe('panelState', () => {
    it('tells written and empty apart, counting an RK written once any entry has text', () => {
        const entry = (paraphrase: string | null) => ({ position: 1, paraphrase, target: null, target_unit: null, capaian: null, achievement: null });
        expect(panelState({ recaps: [] })).toBe('empty');
        expect(panelState({ recaps: [entry('x')] })).toBe('written');
        expect(panelState({ recaps: [entry(null), entry('kedua')] })).toBe('written');
        expect(panelState({ recaps: [entry('  ')] })).toBe('empty');
    });
});

describe('entryText', () => {
    it('searches the kegiatan name too, not only the uraian capaian', () => {
        const bayu = entry(1, 'Bayu', ['Monitoring telah dilakukan']);
        bayu.kegiatan[0].description = 'Melakukan monitoring pengolahan sakernas';

        expect(entryText(bayu)).toContain('sakernas');
        expect(filterEntries([bayu], { query: 'sakernas', onlyUnread: false, person: null, read: new Set() })).toHaveLength(1);
    });
});

describe('rkPercent', () => {
    it('averages the percent of each entry, so entries in different satuan are never added up', () => {
        expect(rkPercent([{ target: 15661, capaian: 13685 }, { target: 238, capaian: 223 }])).toBe(90.54);
        // An entry without a target has no percent and is left out; an empty capaian counts as 0.
        expect(rkPercent([{ target: 4, capaian: null }, { target: null, capaian: 3 }, { target: 2, capaian: 2 }])).toBe(50);
        expect(rkPercent([{ target: null, capaian: null }])).toBeNull();
        expect(rkPercent([])).toBeNull();
    });
});
