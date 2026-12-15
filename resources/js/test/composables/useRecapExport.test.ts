import { describe, it, expect } from 'vitest';
import { buildRecapSheet, paraphrasedOnly, sheetCells, writtenPanels } from '@/composables/useRecapExport';
import type { RecapExport, RecapRow } from '@/types';

function row(overrides: Partial<RecapRow> = {}): RecapRow {
    return {
        row_key: '1:1', performance_plan_id: 1, project_id: 1, rk_description: 'RK', uraian_aggregated: 'uraian anggota',
        target: 4, realization: 2, achievement: 50, obstacle: 'kendala', solution: null, follow_up_plan: null,
        is_overridden: false, contributors: [],
        ...overrides,
    };
}

describe('buildRecapSheet', () => {
    it('groups rows per team and Projek with merged cells, like Rapat Mingguan', () => {
        const data: RecapExport = {
            period_type: 'week',
            week_start: '2026-06-01',
            teams: [
                {
                    team_name: 'MTI',
                    segments: [
                        { project_id: 1, project_name: 'Projek A', rows: [row({ kendala_aggregated: 'Ana: sinyal buruk' }), row({ row_key: '2:1', pj_uraian: 'uraian PJ' })] },
                        { project_id: 2, project_name: 'Projek B', rows: [row({ row_key: '1:2' })] },
                    ],
                    evidences: { notula: ['https://n1', 'https://n2'] },
                },
                { team_name: 'Umum', segments: [], evidences: {} },
            ],
        };

        const { rows, merges } = buildRecapSheet(data);

        expect(rows[0]).toContain('Notula');
        expect(rows[1].slice(0, 6)).toEqual([1, 'MTI', 'Projek A', 'RK', null, 'uraian anggota']);
        expect(rows[2][5]).toBe('uraian PJ');
        expect(rows[3][2]).toBe('Projek B');
        // The meeting sheet has the Permasalahan column the old Excel had, then the evidence columns.
        expect(rows[0][9]).toBe('Permasalahan');
        expect(rows[1][9]).toBe('Ana: sinyal buruk');
        expect(rows[1][10]).toBe('https://n1\nhttps://n2');
        expect(rows[4].slice(0, 6)).toEqual([2, 'Umum', null, null, null, 'Tidak ada kegiatan']);
        // Team "No"/"Tim" span rows 1-3; Projek A spans rows 1-2.
        expect(merges).toContainEqual({ s: { r: 1, c: 1 }, e: { r: 3, c: 1 } });
        expect(merges).toContainEqual({ s: { r: 1, c: 2 }, e: { r: 2, c: 2 } });
    });

    it('lays out a month like the Rapat Bulanan sheet: deadline, permasalahan, solusi and RTL from the kendala tied to the RK', () => {
        const data: RecapExport = {
            period_type: 'month',
            week_start: null,
            teams: [{
                team_name: 'MTI',
                segments: [{ project_id: 1, project_name: 'PES SE2026', rows: [
                    row({ pj_uraian: 'Monitoring PES', kendala_aggregated: 'Ana: hujan', issues: [
                        { issue: 'SLS susah ditemui', solution: 'Pendataan malam', follow_up: 'Tim ACT', deadline: '2026-11-30', status: 'open' },
                        { issue: 'Responden menolak', solution: null, follow_up: 'Libatkan pimpinan', deadline: '2026-12-04', status: 'open' },
                    ] }),
                    row({ row_key: '2:1', pj_uraian: 'Tanpa kendala' }),
                ] }],
                evidences: {},
            }],
        };

        const { rows } = buildRecapSheet(data);

        expect(rows[0].slice(9)).toEqual(['Deadline', 'Permasalahan', 'Solusi', 'Rencana Tindak Lanjut']);
        // The PJ's kendala first, numbered when there are several, then what the members wrote.
        expect(rows[1].slice(9)).toEqual(['30 November 2026\n4 Desember 2026', '1. SLS susah ditemui\n2. Responden menolak\nAna: hujan', '1. Pendataan malam', '1. Tim ACT\n2. Libatkan pimpinan']);
        expect(rows[2].slice(9)).toEqual([null, null, null, null]);
    });

    it('gives each paraphrase entry its own line with its numbers, the RK and its kendala merged over them, and knows the RK of every line', () => {
        const entry = (position: number, paraphrase: string, target: number, capaian: number, achievement: number) => ({ position, paraphrase, target, target_unit: null, capaian, achievement });
        const { rows, merges, rowRecaps } = buildRecapSheet({
            period_type: 'month',
            week_start: null,
            teams: [{
                team_name: 'MTI',
                segments: [{ project_id: 1, project_name: 'PES SE2026', rows: [
                    row({ performance_plan_id: 988, rk_description: 'RK PES', achievement: 90.54, entries: [entry(1, 'Monitoring PES', 15661, 13685, 87.38), entry(2, 'Monitoring PES UB', 238, 223, 93.7)],
                        issues: [{ issue: 'SLS susah ditemui', solution: null, follow_up: null, deadline: '2026-11-30', status: 'open' }] }),
                    row({ performance_plan_id: 346, row_key: '346:1', rk_description: 'RK Peta', pj_uraian: 'Peta', entries: [entry(1, 'Peta', 3, 2, 66.67)] }),
                ] }],
                evidences: {},
            }],
        });

        expect(rows[0].slice(3, 9)).toEqual(['Rencana Kinerja', '#', 'Uraian', 'Target', 'Realisasi', 'Capaian Kinerja (%)']);
        expect(rows[1].slice(3, 9)).toEqual(['RK PES', 1, 'Monitoring PES', 15661, 13685, 87.38]);
        expect(rows[2].slice(3, 9)).toEqual([null, 2, 'Monitoring PES UB', 238, 223, 93.7]);
        expect(rows[1][10]).toBe('SLS susah ditemui');
        expect(rows[3].slice(3, 6)).toEqual(['RK Peta', 1, 'Peta']);
        // The RK and its kendala span both entry lines; the Projek spans all three.
        expect(merges).toContainEqual({ s: { r: 1, c: 3 }, e: { r: 2, c: 3 } });
        expect(merges).toContainEqual({ s: { r: 1, c: 10 }, e: { r: 2, c: 10 } });
        expect(merges).toContainEqual({ s: { r: 1, c: 2 }, e: { r: 3, c: 2 } });
        expect(rowRecaps?.map(r => r && [r.row.performance_plan_id, r.project])).toEqual([null, [988, 'PES SE2026'], [988, 'PES SE2026'], [346, 'PES SE2026']]);
    });

    it('names the team of every row and says why a team has no rows', () => {
        const { rows, rowRecaps } = buildRecapSheet({
            period_type: 'month',
            week_start: null,
            teams: [
                { team_name: 'MTI', segments: [{ project_id: 1, project_name: 'PES', rows: [row({ pj_uraian: 'Monitoring' })] }], evidences: {} },
                { team_name: 'Umum', segments: [], evidences: {}, empty_text: 'PJ belum menulis hasil rapat periode ini.' },
            ],
        });

        expect(rowRecaps?.[1]?.team).toBe('MTI');
        expect(rows[2].slice(1, 6)).toEqual(['Umum', null, null, null, 'PJ belum menulis hasil rapat periode ini.']);
    });

    it('adds the FRA follow-up columns for a quarterly export', () => {
        const { rows } = buildRecapSheet({
            period_type: 'quarter',
            week_start: null,
            teams: [{
                team_name: 'MTI',
                segments: [{ project_id: null, project_name: 'MTI', rows: [row({ follow_up_pic: 'Dewi', follow_up_deadline: '2026-07-01' })] }],
                evidences: {},
            }],
        });

        expect(rows[0].slice(-3)).toEqual(['Link Bukti Tindak Lanjut', 'PIC', 'Batas Waktu']);
        expect(rows[1].slice(-2)).toEqual(['Dewi', '2026-07-01']);
    });
});

describe('sheetCells', () => {
    it('turns merged ranges into rowspans and leaves out the cells they cover, like the sheet in Excel', () => {
        const cells = sheetCells({
            rows: [['No', 'Tim', 'Uraian'], [1, 'MTI', 'a'], [null, null, 'b'], [2, 'Umum', 'c']],
            merges: [{ s: { r: 1, c: 0 }, e: { r: 2, c: 0 } }, { s: { r: 1, c: 1 }, e: { r: 2, c: 1 } }],
        });

        expect(cells[1]).toEqual([{ col: 0, value: 1, rowspan: 2 }, { col: 1, value: 'MTI', rowspan: 2 }, { col: 2, value: 'a', rowspan: 1 }]);
        expect(cells[2]).toEqual([{ col: 2, value: 'b', rowspan: 1 }]);
        expect(cells[3].map(c => c.value)).toEqual([2, 'Umum', 'c']);
    });
});

describe('paraphrasedOnly', () => {
    it('keeps the RK the PJ has written, and drops a Projek left without any', () => {
        const segments = [
            { project_id: 1, project_name: 'A', rows: [row({ pj_uraian: 'ditulis' }), row({ row_key: '2:1', pj_uraian: '  ' })] },
            { project_id: 2, project_name: 'B', rows: [row({ row_key: '1:2' })] },
        ];

        const kept = paraphrasedOnly(segments);

        expect(kept).toHaveLength(1);
        expect(kept[0].rows.map(r => r.pj_uraian)).toEqual(['ditulis']);
    });
});

describe('writtenPanels', () => {
    it('keeps the RK panels whose RK the PJ has written in the period', () => {
        const segments = [{ project_id: 1, project_name: 'A', rows: [row({ performance_plan_id: 7, pj_uraian: 'ditulis' }), row({ row_key: '8:1', performance_plan_id: 8, pj_uraian: null })] }];
        const panels = [{ performance_plan_id: 7 }, { performance_plan_id: 8 }, { performance_plan_id: 9 }];

        expect(writtenPanels(panels, segments).map(p => p.performance_plan_id)).toEqual([7]);
        expect(writtenPanels(panels, [])).toEqual([]);
    });
});
