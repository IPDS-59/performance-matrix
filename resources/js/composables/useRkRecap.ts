import { ref } from 'vue';
import { router } from '@inertiajs/vue3';
import type { RkEntry, RkPanel } from '@/types';

const round2 = (n: number) => Math.round(n * 100) / 100;

/** One paraphrase entry's percent, as the server counts it: capaian over target (empty capaian = 0); null without a target. */
export function entryPercent(target: number | string | null | undefined, capaian: number | string | null | undefined): number | null {
    const t = target === '' || target == null ? null : Number(target);
    if (t === null || !(t > 0)) return null;
    const c = capaian === '' || capaian == null ? 0 : Number(capaian);
    return round2((c / t) * 100);
}

/** An RK's percent: the average of its entries' percents, never their numbers added up (entries may count in different satuan). */
export function rkPercent(entries: Array<{ target: number | string | null | undefined; capaian: number | string | null | undefined }>): number | null {
    const percents = entries.map(e => entryPercent(e.target, e.capaian)).filter((p): p is number => p !== null);
    return percents.length ? round2(percents.reduce((a, b) => a + b, 0) / percents.length) : null;
}

/** What a search matches for one member: their name, each kegiatan name, and every uraian sentence. */
export function entryText(entry: RkEntry): string {
    return [entry.name, ...entry.kegiatan.map(k => k.description), ...entry.lines].join(' ');
}

/** Entries that pass the search, the person filter and the "unread only" switch. */
export function filterEntries(
    entries: RkEntry[],
    opts: { query: string; onlyUnread: boolean; person: number | null; read: ReadonlySet<number> },
): RkEntry[] {
    const query = opts.query.trim().toLowerCase();

    return entries.filter(entry =>
        (opts.person === null || entry.employee_id === opts.person)
        && (!opts.onlyUnread || !opts.read.has(entry.employee_id))
        && (!query || entryText(entry).toLowerCase().includes(query)));
}

/** "Sisipkan": adds one sentence after what the PJ already wrote. */
export function appendSentence(text: string, line: string): string {
    const current = text.trim();
    return current ? `${current} ${line.trim()}` : line.trim();
}

export type PanelState = 'written' | 'empty';

/** Where an RK stands in the meeting: at least one paraphrase entry written, or nothing yet. */
export function panelState(panel: Pick<RkPanel, 'recaps'>): PanelState {
    return panel.recaps.some(r => r.paraphrase?.trim()) ? 'written' : 'empty';
}

/** Evidence of the weekly meeting (notula, foto, daftar hadir): the add form and delete. */
export function useRecapEvidence(getParams: () => { teamId: number | null; weekStart: string }) {
    const show = ref(false);
    const form = ref({ type: 'notula', title: '', url: '', errors: {} as Record<string, string>, processing: false });

    function submit() {
        const { teamId, weekStart } = getParams();
        form.value.processing = true;
        router.post(route('team-recap.evidence.store'), {
            team_id: teamId,
            week_start: weekStart,
            type: form.value.type,
            title: form.value.title,
            url: form.value.url,
        }, {
            preserveScroll: true,
            onSuccess: () => {
                form.value.title = '';
                form.value.url = '';
                show.value = false;
            },
            onError: (errors: Record<string, string>) => { form.value.errors = errors; },
            onFinish: () => { form.value.processing = false; },
        });
    }

    function remove(id: number) {
        router.delete(route('team-recap.evidence.destroy', id), { preserveScroll: true });
    }

    return { show, form, submit, remove };
}

export const evidenceTypeLabel: Record<string, string> = { notula: 'Notula', photo: 'Foto', attendance: 'Daftar Hadir' };
