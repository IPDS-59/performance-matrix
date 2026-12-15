<script setup lang="ts">
import { router, useForm, usePage } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import { Search } from 'lucide-vue-next';
import type { RkPanel } from '@/types';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Textarea } from '@/Components/ui/textarea';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/Components/ui/select';
import InputError from '@/Components/InputError.vue';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/Components/ui/dialog';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/ui/table';
import { appendSentence, entryPercent, entryText, filterEntries, rkPercent } from '@/composables/useRkRecap';
import { achievementPercent, periodText, withUnit } from '@/composables/useAchievement';
import { useDateFormat } from '@/composables/useDateFormat';

/**
 * One RK in a week or month. Left: what the members wrote (read only). Right: what the PJ
 * writes, and one target, satuan and capaian for the whole RK. No text is filled in for the PJ.
 */
const props = defineProps<{
    panel: RkPanel;
    teamId: number;
    periodType: 'week' | 'month';
    /** Any date of the period; the server takes the Monday or the 1st. */
    periodStart: string;
    /** The PJ or the RK's PIC. */
    canEdit: boolean;
}>();

// The head reads figures and status; the PJ's paraphrase is a working text for the team, not for the head.
const role = usePage().props.auth.user.role;
// Only whoever may edit the paraphrase (PJ, the RK's PIC) and admins see it; the server holds the text back for everyone else.
const isHead = !(props.canEdit || role === 'admin');

// Several paraphrase entries per RK, each with its own target, satuan and capaian (asked 2026-12-01).
interface EntryForm { paraphrase: string; target: string | number; target_unit: string; capaian: string | number }
const blankEntry = (): EntryForm => ({ paraphrase: '', target: '', target_unit: props.panel.default_unit ?? '', capaian: '' });
// Month only: the RK's kendala, the Rapat Bulanan sheet's permasalahan, solusi, RTL and deadline (was the "Kendala Bulanan" page).
interface IssueForm { issue: string; solution: string; follow_up: string; deadline: string }
const isMonth = props.periodType === 'month';
const form = useForm({ entries: [] as EntryForm[], issues: [] as IssueForm[] });
// The entry "Sisipkan" writes into.
const active = ref(0);
watch(() => [props.panel.performance_plan_id, props.panel.recaps, props.panel.issues] as const, () => {
    form.clearErrors();
    form.entries = props.panel.recaps.length
        ? props.panel.recaps.map(r => ({ paraphrase: r.paraphrase ?? '', target: r.target ?? '', target_unit: r.target_unit ?? props.panel.default_unit ?? '', capaian: r.capaian ?? '' }))
        : [blankEntry()];
    form.issues = (props.panel.issues ?? []).map(i => ({ issue: i.issue, solution: i.solution ?? '', follow_up: i.follow_up ?? '', deadline: i.deadline ?? '' }));
    active.value = 0;
}, { immediate: true });

const addIssue = () => form.issues.push({ issue: '', solution: '', follow_up: '', deadline: '' });
const removeIssue = (i: number) => form.issues.splice(i, 1);
const issueError = (i: number) => {
    const errors = form.errors as Record<string, string | undefined>;
    return errors[`issues.${i}.issue`] || errors[`issues.${i}.solution`] || errors[`issues.${i}.follow_up`] || errors[`issues.${i}.deadline`];
};

function addEntry() {
    form.entries.push(blankEntry());
    active.value = form.entries.length - 1;
}
function removeEntry(i: number) {
    form.entries.splice(i, 1);
    if (!form.entries.length) form.entries.push(blankEntry());
    active.value = Math.min(active.value, form.entries.length - 1);
}
const entryError = (i: number) => {
    const errors = form.errors as Record<string, string | undefined>;
    return errors[`entries.${i}.paraphrase`] || errors[`entries.${i}.target`] || errors[`entries.${i}.capaian`] || errors[`entries.${i}.target_unit`];
};
const written = computed(() => props.panel.recaps.filter(r => r.paraphrase?.trim()));

const dialogOpen = ref(false);
const editable = computed(() => props.canEdit);

// Reading state lives in the browser for this meeting; nothing is stored.
const read = reactive(new Set<number>());
const open = reactive(new Set<number>());
const query = ref('');
const onlyUnread = ref(false);
const person = ref<number | null>(null);

// The members table of a big team stays short: the first rows, a search, and "Tampilkan semua" for the rest in a scrolling box.
const PREVIEW = 5;
const tableQuery = ref('');
const tableExpanded = ref(false);
const tableMatches = computed(() => {
    const q = tableQuery.value.trim().toLowerCase();
    return q ? props.panel.entries.filter(e => entryText(e).toLowerCase().includes(q)) : props.panel.entries;
});
const { formatDate } = useDateFormat();
const kegiatanDate = (k: { date_start: string; date_end: string }) => periodText({ ...k, time_start: null, time_end: null }, d => formatDate(d, { day: 'numeric', month: 'short' }));
const tableRows = computed(() => (tableExpanded.value || tableQuery.value.trim() ? tableMatches.value : tableMatches.value.slice(0, PREVIEW)));

const shown = computed(() => filterEntries(props.panel.entries, { query: query.value, onlyUnread: onlyUnread.value, person: person.value, read }));
const readCount = computed(() => props.panel.entries.filter(e => read.has(e.employee_id)).length);

function toggle(id: number) {
    if (open.has(id)) open.delete(id); else open.add(id);
    read.add(id);
}

function insert(line: string) {
    const entry = form.entries[active.value];
    if (editable.value && entry) entry.paraphrase = appendSentence(entry.paraphrase, line);
}

const key = () => ({ team_id: props.teamId, performance_plan_id: props.panel.performance_plan_id, period_type: props.periodType, period_start: props.periodStart });

function save() {
    form.transform((data: { entries: EntryForm[]; issues: IssueForm[] }) => ({
        ...key(),
        entries: data.entries.map(e => ({
            paraphrase: e.paraphrase || null,
            target: e.target === '' ? null : e.target,
            target_unit: e.target_unit || null,
            capaian: e.capaian === '' ? null : e.capaian,
        })),
        ...(isMonth ? { issues: data.issues.map(i => ({ issue: i.issue || null, solution: i.solution || null, follow_up: i.follow_up || null, deadline: i.deadline || null })) } : {}),
    })).post(route('team-recap.rk.store'), { preserveScroll: true, onSuccess: () => (dialogOpen.value = false) });
}

// The RK's percent is the average of its entries' percents (rkPercent), never their numbers added up.
const formPercent = computed(() => rkPercent(form.entries));
const savedPercent = computed(() => rkPercent(props.panel.recaps));
const pct = (n: number | null) => (n === null ? '–' : `${String(n).replace('.', ',')}%`);
</script>

<template>
    <section class="rounded-lg border bg-white" :aria-label="panel.rk_description">
        <div class="flex flex-wrap items-center gap-3 border-b px-4 py-3">
            <h2 class="text-sm font-semibold">
                {{ panel.rk_description }}
                <span class="font-normal text-gray-600">{{ panel.project_name ? `${panel.project_name} · ` : '' }}{{ panel.entry_count }} kegiatan dari {{ panel.entries.length }} anggota</span>
            </h2>
            <Button v-if="!isHead" class="ml-auto" size="sm" :variant="written.length || !canEdit ? 'outline' : 'default'" @click="dialogOpen = true">
                {{ !canEdit ? 'Lihat parafrase' : written.length ? 'Ubah parafrase' : 'Isi parafrase' }}
            </Button>
        </div>

        <!-- Summary of what the PJ wrote: one line per paraphrase entry, each with its own numbers -->
        <div class="space-y-2 border-b px-4 py-3 text-sm">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <span class="text-xs font-semibold uppercase tracking-wide text-gray-600">Parafrase PJ<template v-if="panel.recaps.length"> · {{ panel.recaps.length }} entri</template></span>
                <span class="tabular-nums">Persen RK <strong>{{ pct(savedPercent) }}</strong><span v-if="panel.recaps.length > 1" class="text-gray-600"> · rata-rata entri</span></span>
            </div>
            <p v-if="!panel.recaps.length" class="text-gray-600">{{ isHead ? 'Belum ditulis.' : canEdit ? 'Belum ada parafrase. Tekan “Isi parafrase”.' : 'Belum ada parafrase. PJ tim atau PIC RK yang mengisinya.' }}</p>
            <table v-else class="w-full text-sm">
                <thead class="text-left text-xs text-gray-600">
                    <tr>
                        <th scope="col" class="w-8 py-1 pr-2 font-medium">#</th>
                        <th v-if="!isHead" scope="col" class="py-1 pr-2 font-medium">Parafrase</th>
                        <th scope="col" class="py-1 pr-2 text-right font-medium">Target</th>
                        <th scope="col" class="py-1 pr-2 text-right font-medium">Capaian</th>
                        <th scope="col" class="py-1 text-right font-medium">%</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="r in panel.recaps" :key="r.position" class="border-t align-top">
                        <td class="py-1.5 pr-2 text-gray-600">{{ r.position }}</td>
                        <td v-if="!isHead" class="whitespace-pre-line py-1.5 pr-2 text-gray-900">{{ r.paraphrase || '–' }}</td>
                        <td class="whitespace-nowrap py-1.5 pr-2 text-right tabular-nums">{{ withUnit(r.target, r.target_unit) }}</td>
                        <td class="whitespace-nowrap py-1.5 pr-2 text-right tabular-nums">{{ withUnit(r.capaian, r.target_unit) }}</td>
                        <td class="whitespace-nowrap py-1.5 text-right font-medium tabular-nums">{{ pct(r.achievement) }}</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- Month: the kendala of the RK -->
        <div v-if="isMonth && !isHead" class="space-y-1 border-b px-4 py-3 text-sm">
            <span class="text-xs font-semibold uppercase tracking-wide text-gray-600">Kendala bulan ini<template v-if="panel.issues.length"> · {{ panel.issues.length }}</template></span>
            <p v-if="!panel.issues.length" class="text-gray-600">Tidak ada kendala.</p>
            <ol v-else class="list-decimal space-y-1 pl-5">
                <li v-for="(i, n) in panel.issues" :key="n">
                    {{ i.issue }}<span v-if="i.deadline" class="text-gray-600"> · deadline {{ formatDate(i.deadline) }}</span>
                    <p v-if="i.solution" class="text-gray-600">Solusi: {{ i.solution }}</p>
                    <p v-if="i.follow_up" class="text-gray-600">Tindak lanjut: {{ i.follow_up }}</p>
                </li>
            </ol>
        </div>

        <!-- Members: short table, click for the full lines -->
        <div v-if="panel.entries.length > PREVIEW" class="relative border-b px-4 py-2">
            <Search class="pointer-events-none absolute left-7 top-4 h-4 w-4 text-gray-500" aria-hidden="true" />
            <Input v-model="tableQuery" class="h-9 max-w-xs pl-9" placeholder="Cari anggota" :aria-label="`Cari anggota di ${panel.rk_description}`" />
        </div>
        <div :class="tableExpanded || tableQuery.trim() ? 'max-h-96 overflow-y-auto' : ''">
        <Table>
            <TableHeader><TableRow><TableHead>Anggota</TableHead><TableHead>Kegiatan</TableHead><TableHead>Target</TableHead><TableHead>Capaian</TableHead></TableRow></TableHeader>
            <TableBody>
                <TableRow v-for="e in tableRows" :key="e.employee_id" class="cursor-pointer" tabindex="0" @click="dialogOpen = true; person = e.employee_id" @keydown.enter="dialogOpen = true; person = e.employee_id">
                    <TableCell class="whitespace-nowrap font-medium">{{ e.name }}</TableCell>
                    <!-- One line per kegiatan, with its own numbers: kegiatan with different satuan are not added up. -->
                    <TableCell class="max-w-sm text-gray-600"><p v-for="k in e.kegiatan" :key="k.id" class="truncate">{{ k.description }}</p></TableCell>
                    <TableCell class="tabular-nums"><p v-for="k in e.kegiatan" :key="k.id" class="whitespace-nowrap">{{ withUnit(k.target, k.unit) }}</p></TableCell>
                    <TableCell class="tabular-nums"><p v-for="k in e.kegiatan" :key="k.id" class="whitespace-nowrap">{{ withUnit(k.capaian, k.unit) }}<template v-if="achievementPercent(k.capaian, k.target) !== null"> ({{ achievementPercent(k.capaian, k.target) }}%)</template></p></TableCell>
                </TableRow>
            </TableBody>
        </Table>
        </div>
        <p v-if="panel.entries.length && !tableRows.length" class="px-4 py-4 text-center text-sm text-gray-600">Tidak ada anggota yang cocok.</p>
        <div v-if="panel.entries.length > PREVIEW && !tableQuery.trim()" class="border-t px-4 py-2 text-center">
            <Button variant="ghost" size="sm" :aria-expanded="tableExpanded" @click="tableExpanded = !tableExpanded">
                {{ tableExpanded ? 'Ciutkan' : `Tampilkan semua ${panel.entries.length} anggota` }}
            </Button>
        </div>
        <p v-if="!panel.entries.length" class="px-4 py-6 text-center text-sm text-gray-600">Belum ada kegiatan anggota untuk RK ini.</p>

        <Dialog :open="dialogOpen" @update:open="(v: boolean) => { dialogOpen = v; if (!v) person = null; }">
            <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-5xl">
                <DialogHeader>
                    <DialogTitle>{{ isMonth ? 'Parafrase dan kendala' : 'Parafrase' }}: {{ panel.rk_description }}</DialogTitle>
                    <DialogDescription>Baca kontribusi anggota di kiri, lalu tulis parafrase di kanan. Tidak ada isi otomatis.</DialogDescription>
                </DialogHeader>
                <div class="grid overflow-hidden rounded-lg border lg:grid-cols-[minmax(0,1.05fr)_minmax(0,1fr)]">
                    <div class="min-w-0 border-b bg-gray-50/60 p-4 lg:border-b-0 lg:border-r">
                        <div class="mb-2 flex items-center justify-between text-xs font-semibold uppercase tracking-wide text-gray-600">
                            <span>Kontribusi anggota</span><span class="tabular-nums">Dibaca {{ readCount }}/{{ panel.entries.length }}</span>
                        </div>
                        <div class="relative mb-2">
                            <Search class="pointer-events-none absolute left-3 top-2.5 h-4 w-4 text-gray-500" aria-hidden="true" />
                            <Input v-model="query" class="pl-9" placeholder="Cari nama atau isi kegiatan" aria-label="Cari anggota" />
                        </div>
                        <div class="mb-2 flex flex-wrap items-center justify-between gap-2 text-xs text-gray-600">
                            <label class="flex items-center gap-1.5"><input v-model="onlyUnread" type="checkbox" class="h-4 w-4" /> Belum dibaca saja</label>
                            <Select v-if="panel.entries.length > 1" :model-value="person === null ? 'all' : String(person)" @update:model-value="(v) => (person = v === 'all' ? null : Number(v))">
                                <SelectTrigger class="h-8 w-44 text-xs" aria-label="Pilih anggota"><SelectValue /></SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">Semua anggota</SelectItem>
                                    <SelectItem v-for="e in panel.entries" :key="e.employee_id" :value="String(e.employee_id)">{{ e.name }}</SelectItem>
                                </SelectContent>
                            </Select>
                            <span>Menampilkan {{ shown.length }} dari {{ panel.entries.length }}</span>
                        </div>

                        <details v-if="panel.weeks.length" class="mb-2 rounded-lg border bg-white">
                            <summary class="cursor-pointer px-3 py-2 text-sm font-semibold">Parafrase mingguan bulan ini ({{ panel.weeks.length }})</summary>
                            <ul class="space-y-1.5 px-3 pb-3 text-sm">
                                <li v-for="w in panel.weeks" :key="w.start" class="flex items-start gap-2">
                                    <span class="flex-1"><span class="font-medium">{{ w.label }}:</span> {{ w.paraphrase }}</span>
                                    <Button size="sm" variant="outline" class="h-7 text-xs" :disabled="!editable" @click="insert(w.paraphrase)">Sisipkan</Button>
                                </li>
                            </ul>
                        </details>

                        <ul class="max-h-80 space-y-2 overflow-y-auto pr-1">
                            <li v-for="e in shown" :key="e.employee_id" class="rounded-lg border bg-white">
                                <button type="button" class="flex w-full items-baseline gap-2 px-3 py-2 text-left text-sm" :aria-expanded="open.has(e.employee_id)" @click="toggle(e.employee_id)">
                                    <span class="whitespace-nowrap font-semibold">{{ e.name }}<span v-if="read.has(e.employee_id)" class="ml-1 text-green-700" aria-label="sudah dibaca">✓</span></span>
                                    <span v-if="!open.has(e.employee_id)" class="min-w-0 flex-1 truncate text-gray-600">{{ e.kegiatan[0]?.description ?? e.lines[0] }}</span>
                                </button>
                                <div v-if="open.has(e.employee_id)" class="space-y-2 px-3 pb-3 text-sm">
                                    <!-- Each kegiatan with its own target and capaian; they are not added up. -->
                                    <div v-for="k in e.kegiatan" :key="k.id" class="space-y-1.5 border-t pt-2 first:border-t-0 first:pt-0">
                                        <!-- The kegiatan name heads its uraian; without an uraian the name itself is the line to insert. -->
                                        <p v-if="k.from_note" class="text-xs font-semibold text-gray-800">{{ k.description }} <span class="font-normal text-gray-500">· {{ kegiatanDate(k) }}</span></p>
                                        <p v-else class="text-xs text-gray-500">{{ kegiatanDate(k) }} · belum ada uraian capaian</p>
                                        <div v-for="line in k.lines" :key="line" class="flex items-start gap-2">
                                            <span class="flex-1">{{ line }}</span>
                                            <Button size="sm" variant="outline" class="h-7 text-xs" :disabled="!editable" @click="insert(line)">Sisipkan</Button>
                                        </div>
                                        <p class="text-xs tabular-nums text-gray-700">
                                            Target {{ withUnit(k.target, k.unit) }} · Capaian {{ withUnit(k.capaian, k.unit) }}
                                            <template v-if="achievementPercent(k.capaian, k.target) !== null">({{ achievementPercent(k.capaian, k.target) }}%)</template>
                                        </p>
                                    </div>
                                    <p class="text-xs text-gray-600">Diisi {{ e.name.split(' ')[0] }} sendiri. PJ tidak mengubahnya.</p>
                                </div>
                            </li>
                        </ul>
                        <p v-if="!shown.length" class="py-6 text-center text-sm text-gray-600">{{ panel.entries.length ? 'Tidak ada anggota yang cocok.' : 'Belum ada kegiatan anggota untuk RK ini.' }}</p>
                    </div>

                    <form class="min-w-0 space-y-3 p-4" @submit.prevent="save()">
                        <div class="flex flex-wrap items-baseline justify-between gap-2">
                            <span class="text-xs font-semibold uppercase tracking-wide text-gray-600">Parafrase PJ · {{ form.entries.length }} entri</span>
                            <span class="text-sm tabular-nums text-gray-700">Persen RK <strong>{{ pct(formPercent) }}</strong><span v-if="form.entries.length > 1"> (rata-rata entri)</span></span>
                        </div>
                        <!-- One block per paraphrase entry; "Sisipkan" writes into the active (blue) one. -->
                        <fieldset v-for="(entry, i) in form.entries" :key="i" :class="['space-y-2 rounded-lg border p-3', i === active ? 'border-primary ring-1 ring-primary bg-primary/5' : 'border-gray-200']" @focusin="active = i">
                            <legend class="sr-only">Entri {{ i + 1 }}</legend>
                            <div class="flex items-center justify-between">
                                <button type="button" class="text-sm font-semibold text-gray-800" :aria-pressed="i === active" @click="active = i">Entri {{ i + 1 }}<span v-if="i === active" class="ml-1 font-normal text-primary">· tujuan Sisipkan</span></button>
                                <Button v-if="editable && form.entries.length > 1" type="button" variant="ghost" size="sm" class="h-8 text-red-700" :aria-label="`Hapus entri ${i + 1}`" @click="removeEntry(i)">Hapus</Button>
                            </div>
                            <Label :for="`rk-p-${i}`" class="sr-only">Parafrase entri {{ i + 1 }}</Label>
                            <Textarea :id="`rk-p-${i}`" v-model="entry.paraphrase" :rows="3" :disabled="!editable" placeholder="Tulis parafrase sendiri. Pakai “Sisipkan” di kiri untuk mengambil satu kalimat." />
                            <div class="grid grid-cols-[1fr_1fr_1fr_auto] items-end gap-2">
                                <div class="space-y-1"><Label :for="`rk-t-${i}`" class="text-xs">Target</Label><Input :id="`rk-t-${i}`" v-model="entry.target" type="number" min="0" step="any" :disabled="!editable" /></div>
                                <div class="space-y-1"><Label :for="`rk-u-${i}`" class="text-xs">Satuan</Label><Input :id="`rk-u-${i}`" v-model="entry.target_unit" :disabled="!editable" /></div>
                                <div class="space-y-1"><Label :for="`rk-c-${i}`" class="text-xs">Capaian</Label><Input :id="`rk-c-${i}`" v-model="entry.capaian" type="number" min="0" step="any" :disabled="!editable" /></div>
                                <span class="pb-2 text-base font-semibold tabular-nums">{{ pct(entryPercent(entry.target, entry.capaian)) }}</span>
                            </div>
                            <InputError :message="entryError(i)" />
                        </fieldset>
                        <Button v-if="editable" type="button" variant="outline" size="sm" class="border-dashed" @click="addEntry">+ Tambah parafrase</Button>

                        <!-- Month: kendala of the RK, for the Rapat Bulanan sheet and the quarter's analysis -->
                        <div v-if="isMonth" class="space-y-2 border-t pt-3">
                            <span class="text-xs font-semibold uppercase tracking-wide text-gray-600">Kendala bulan ini · {{ form.issues.length }}</span>
                            <p v-if="!form.issues.length" class="text-sm text-gray-600">Tidak ada kendala. Kosongkan bila RK ini lancar.</p>
                            <fieldset v-for="(issue, i) in form.issues" :key="i" class="space-y-2 rounded-lg border border-gray-200 p-3">
                                <legend class="sr-only">Kendala {{ i + 1 }}</legend>
                                <div class="flex items-center justify-between">
                                    <span class="text-sm font-semibold text-gray-800">Kendala {{ i + 1 }}</span>
                                    <Button v-if="editable" type="button" variant="ghost" size="sm" class="h-8 text-red-700" :aria-label="`Hapus kendala ${i + 1}`" @click="removeIssue(i)">Hapus</Button>
                                </div>
                                <div class="space-y-1"><Label :for="`rk-k-${i}`" class="text-xs">Permasalahan</Label><Textarea :id="`rk-k-${i}`" v-model="issue.issue" :rows="2" :disabled="!editable" /></div>
                                <div class="grid gap-2 sm:grid-cols-2">
                                    <div class="space-y-1"><Label :for="`rk-s-${i}`" class="text-xs">Solusi</Label><Textarea :id="`rk-s-${i}`" v-model="issue.solution" :rows="2" :disabled="!editable" /></div>
                                    <div class="space-y-1"><Label :for="`rk-r-${i}`" class="text-xs">Rencana tindak lanjut</Label><Textarea :id="`rk-r-${i}`" v-model="issue.follow_up" :rows="2" :disabled="!editable" /></div>
                                </div>
                                <div class="max-w-48 space-y-1"><Label :for="`rk-d-${i}`" class="text-xs">Deadline</Label><Input :id="`rk-d-${i}`" v-model="issue.deadline" type="date" :disabled="!editable" /></div>
                                <InputError :message="issueError(i)" />
                            </fieldset>
                            <Button v-if="editable" type="button" variant="outline" size="sm" class="border-dashed" @click="addIssue">+ Tambah kendala</Button>
                        </div>

                        <div class="flex flex-wrap items-center gap-2">
                            <Button type="submit" :disabled="!editable || form.processing">Simpan</Button>
                            <span class="ml-auto text-sm text-gray-600">{{ canEdit ? '' : 'Hanya PJ atau PIC RK yang dapat mengubah' }}</span>
                        </div>
                    </form>
                </div>
            </DialogContent>
        </Dialog>
    </section>
</template>
