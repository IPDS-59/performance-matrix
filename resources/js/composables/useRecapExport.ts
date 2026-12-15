import { ref } from 'vue';
import * as XLSX from 'xlsx';
import type { RecapExport, RecapPeriodType, RecapRow, RecapSegment } from '@/types';

type Cell = string | number | null;

export interface RecapSheet {
    rows: Cell[][];
    merges: XLSX.Range[];
    /** The recap row and Projek of each sheet row, header and team-only rows null: a page opens that RK from it. */
    rowRecaps?: Array<SheetRecap | null>;
}

export interface SheetRecap {
    row: RecapRow;
    project: string;
    team: string;
}

const BASE_HEADER = ['No', 'Tim PJK', 'Projek', 'Rencana Kinerja', 'Uraian', 'Target', 'Realisasi', 'Capaian Kinerja (%)'];
// Week and month: one line per paraphrase entry of the PJ, numbered in "#".
const MEETING_HEADER = ['No', 'Tim PJK', 'Projek', 'Rencana Kinerja', '#', 'Uraian', 'Target', 'Realisasi', 'Capaian Kinerja (%)'];
const FRA_TEXT_HEADER = ['Permasalahan', 'Solusi', 'Rencana Tindak Lanjut'];
const KENDALA_HEADER = 'Permasalahan';
const WEEK_HEADER = ['Notula', 'Dokumentasi', 'Daftar Hadir'];
const FRA_HEADER = ['Link Bukti Tindak Lanjut', 'PIC', 'Batas Waktu'];
// The Rapat Bulanan sheet: deadline, permasalahan, solusi and RTL per row, from the kendala the PJ tied to the RK.
const MONTH_HEADER = ['Deadline', 'Permasalahan', 'Solusi', 'Rencana Tindak Lanjut'];

export function uraianOf(row: RecapRow): string | null {
    return row.pj_uraian || row.uraian_aggregated || null;
}

const longDate = (d: string) => new Date(`${d}T00:00:00`).toLocaleDateString('id-ID', { day: 'numeric', month: 'long', year: 'numeric' });

/** One line per kendala, numbered when the RK has several (the number stays with its kendala when a field is empty). */
function listed(values: Array<string | null | undefined>, numbered: boolean, extra: string | null = null): string | null {
    const lines = values.flatMap((v, i) => (v?.trim() ? [numbered ? `${i + 1}. ${v.trim()}` : v.trim()] : []));
    if (extra?.trim()) lines.push(extra.trim());
    return lines.length ? lines.join('\n') : null;
}

/** The month's deadline, permasalahan, solusi and RTL cells of one row: the PJ's kendala first, then the members' own. */
export function monthCells(row: RecapRow): Cell[] {
    const issues = row.issues ?? [];
    const many = issues.length > 1;
    return [
        listed(issues.map(i => (i.deadline ? longDate(i.deadline) : null)), false),
        listed(issues.map(i => i.issue), many, row.kendala_aggregated ?? null),
        listed(issues.map(i => i.solution), many),
        listed(issues.map(i => i.follow_up), many),
    ];
}

/**
 * Lay out the recap like the old Rapat Mingguan / Rapat Bulanan sheets:
 * one block per team, rows grouped by Projek, team and Projek cells merged.
 */
export function buildRecapSheet(data: RecapExport): RecapSheet {
    const type = data.period_type;
    const meeting = type !== 'quarter';
    const base = meeting ? MEETING_HEADER : BASE_HEADER;
    // The RK's own cells after the numbers: the week's Permasalahan the old Excel had, the month's Rapat Bulanan columns,
    // the quarter's text and follow-up columns.
    const rkHeader = type === 'quarter' ? [...FRA_TEXT_HEADER, ...FRA_HEADER] : type === 'month' ? MONTH_HEADER : [KENDALA_HEADER];
    const header = [...base, ...rkHeader, ...(type === 'week' ? WEEK_HEADER : [])];
    const uraianAt = base.indexOf('Uraian');
    const rkAt = base.length;
    const evidenceAt = header.indexOf('Notula');
    const rows: Cell[][] = [header];
    const rowRecaps: Array<SheetRecap | null> = [null];
    const merges: XLSX.Range[] = [];
    const mergeDown = (col: number, from: number, to: number) => {
        if (to > from) merges.push({ s: { r: from, c: col }, e: { r: to, c: col } });
    };

    data.teams.forEach((team, index) => {
        const teamStart = rows.length;
        const evidence = type === 'week'
            ? [team.evidences.notula, team.evidences.photo, team.evidences.attendance].map((urls) => urls?.join('\n') ?? null)
            : [];

        const segments = team.segments.filter((seg) => seg.rows.length);
        if (!segments.length) {
            const line: Cell[] = Array(header.length).fill(null);
            line[0] = index + 1; line[1] = team.team_name; line[uraianAt] = team.empty_text ?? 'Tidak ada kegiatan';
            rows.push(line);
            rowRecaps.push(null);
            evidence.forEach((value, i) => { rows[teamStart][evidenceAt + i] = value; });
            return;
        }

        segments.forEach((seg) => {
            const projectStart = rows.length;
            seg.rows.forEach((row) => {
                const rkCells: Cell[] = type === 'quarter'
                    ? [row.obstacle || row.kendala_aggregated || null, row.solution, row.follow_up_plan, row.follow_up_evidence_url ?? null, row.follow_up_pic ?? null, row.follow_up_deadline ?? null]
                    : type === 'month' ? monthCells(row) : [row.kendala_aggregated ?? null];
                const tail: Cell[] = type === 'week' ? [null, null, null] : [];

                if (!meeting) {
                    rows.push([null, null, null, row.rk_description, uraianOf(row), row.target, row.realization, row.achievement, ...rkCells, ...tail]);
                    rowRecaps.push({ row, project: seg.project_name, team: team.team_name });
                    return;
                }
                // One line per paraphrase entry with its own numbers; without entries, the RK's own line as before.
                const lines = row.entries?.length
                    ? row.entries.map((e): Cell[] => [e.position, e.paraphrase, e.target, e.capaian, e.achievement])
                    : [[null, uraianOf(row), row.target, row.realization, row.achievement] as Cell[]];
                const rkStart = rows.length;
                lines.forEach((cells, i) => {
                    rows.push([null, null, null, i === 0 ? row.rk_description : null, ...cells, ...(i === 0 ? rkCells : rkCells.map(() => null)), ...tail]);
                    rowRecaps.push({ row, project: seg.project_name, team: team.team_name });
                });
                // The RK and its own cells span its entry lines.
                [3, ...rkCells.map((_, i) => rkAt + i)].forEach((col) => mergeDown(col, rkStart, rows.length - 1));
            });
            rows[projectStart][2] = seg.project_name;
            mergeDown(2, projectStart, rows.length - 1);
        });

        rows[teamStart][0] = index + 1;
        rows[teamStart][1] = team.team_name;
        evidence.forEach((value, i) => { rows[teamStart][evidenceAt + i] = value; });
        const teamEnd = rows.length - 1;
        [0, 1, ...evidence.map((_, i) => evidenceAt + i)].forEach((col) => mergeDown(col, teamStart, teamEnd));
    });

    return { rows, merges, rowRecaps };
}

export interface SheetCell {
    col: number;
    value: Cell;
    rowspan: number;
}

/**
 * The sheet as HTML table cells: a merged range becomes one cell with a rowspan, and the cells it covers are left out,
 * so the page shows the same blocks as the downloaded Excel.
 */
export function sheetCells(sheet: RecapSheet): SheetCell[][] {
    const span = new Map<string, number>();
    const covered = new Set<string>();
    for (const m of sheet.merges) {
        span.set(`${m.s.r}:${m.s.c}`, m.e.r - m.s.r + 1);
        for (let r = m.s.r + 1; r <= m.e.r; r++) covered.add(`${r}:${m.s.c}`);
    }

    return sheet.rows.map((cells, r) => cells.flatMap((value, col) => (covered.has(`${r}:${col}`) ? [] : [{ col, value, rowspan: span.get(`${r}:${col}`) ?? 1 }])));
}

/** Only the RK the PJ has written a paraphrase for; a Projek left without any is dropped. */
export function paraphrasedOnly(segments: RecapSegment[]): RecapSegment[] {
    return segments
        .map(seg => ({ ...seg, rows: seg.rows.filter(row => !!row.pj_uraian?.trim()) }))
        .filter(seg => seg.rows.length > 0);
}

/** The RK panels the PJ has written about in the period, judged like the meeting sheet: by the paraphrase in the results. */
export function writtenPanels<T extends { performance_plan_id: number }>(panels: T[], segments: RecapSegment[]): T[] {
    const written = new Set(paraphrasedOnly(segments).flatMap(s => s.rows.map(r => r.performance_plan_id)));
    return panels.filter(p => written.has(p.performance_plan_id));
}

/**
 * Download the office-wide recap for a period as .xlsx.
 */
export function useRecapExport() {
    const exporting = ref(false);
    const error = ref<string | null>(null);

    async function download(params: { period_type: RecapPeriodType } & Record<string, string | number>, filename: string) {
        exporting.value = true;
        error.value = null;
        try {
            const query = new URLSearchParams(Object.entries(params).map(([k, v]) => [k, String(v)]));
            const response = await fetch(`${route('team-recap.export')}?${query}`, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });
            if (!response.ok) throw new Error('Gagal mengambil data rekap.');

            const { rows, merges } = buildRecapSheet(await response.json() as RecapExport);
            const sheet = XLSX.utils.aoa_to_sheet(rows);
            sheet['!merges'] = merges;
            const widths: Record<string, number> = { 'No': 4, 'Tim PJK': 22, 'Projek': 28, 'Rencana Kinerja': 36, '#': 4, 'Uraian': 48 };
            sheet['!cols'] = rows[0].map((name) => ({ wch: widths[String(name)] ?? 24 }));

            const book = XLSX.utils.book_new();
            XLSX.utils.book_append_sheet(book, sheet, 'Rekap');
            XLSX.writeFile(book, filename);
        } catch (e: unknown) {
            error.value = e instanceof Error ? e.message : 'Gagal mengunduh rekap.';
        } finally {
            exporting.value = false;
        }
    }

    return { exporting, error, download };
}
