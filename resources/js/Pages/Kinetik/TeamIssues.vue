<script setup lang="ts">
import AppLayout from '@/Layouts/AppLayout.vue';
import ConfirmDialog from '@/Components/ConfirmDialog.vue';
import FormDialog from '@/Components/FormDialog.vue';
import InputError from '@/Components/InputError.vue';
import SearchableSelect from '@/Components/SearchableSelect.vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { ChevronLeft, ChevronRight, ClipboardCopy, Pencil, Plus, Trash2 } from 'lucide-vue-next';
import type { TeamIssueRow, TeamOption } from '@/types';
import { Badge } from '@/Components/ui/badge';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/Components/ui/select';
import { Textarea } from '@/Components/ui/textarea';

/** The monthly problems of a team for the quarter's analysis. Everyone who sees the team reads; only the PJ writes. */
const props = defineProps<{
    teams: TeamOption[];
    selectedTeamId: number | null;
    year: number;
    quarter: number;
    issues: TeamIssueRow[];
    /** The team's RK; a kendala tied to one shows on that RK's row of the monthly recap. Empty until the release's migration ran. */
    rkOptions?: Array<{ value: number; label: string }>;
    canManage: boolean;
}>();

const MONTHS = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
const STATUS = { open: 'Terbuka', in_progress: 'Dalam proses', done: 'Selesai' } as const;
const STATUS_TONE = { open: 'bg-red-50 text-red-700', in_progress: 'bg-amber-50 text-amber-800', done: 'bg-green-50 text-green-700' } as const;

const quarterMonths = computed(() => [1, 2, 3].map((i) => props.quarter * 3 - 3 + i));
const teamOptions = computed(() => props.teams.map((t) => ({ value: t.id, label: t.name })));
const openCount = computed(() => props.issues.filter((i) => i.status !== 'done').length);

function go(params: Record<string, number | undefined>) {
    router.get(route('team-issues.index'), { team: props.selectedTeamId ?? undefined, year: props.year, quarter: props.quarter, ...params }, { preserveState: false });
}
const pickTeam = (id: number | null) => id !== null && go({ team: id });
const shiftYear = (delta: number) => go({ year: props.year + delta });

const dateLabel = (d: string | null) => (d ? new Date(`${d}T00:00:00`).toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' }) : '');

// ── form ────────────────────────────────────────────────────────────────────
const dialogOpen = ref(false);
const editing = ref<TeamIssueRow | null>(null);
const form = useForm({
    team_id: props.selectedTeamId as number | null,
    year: props.year,
    month: quarterMonths.value[0],
    performance_plan_id: null as number | null,
    issue: '',
    solution: '',
    follow_up: '',
    pic: '',
    deadline: '',
    status: 'open' as TeamIssueRow['status'],
    evidence_url: '',
});

function openForm(row: TeamIssueRow | null) {
    editing.value = row;
    form.clearErrors();
    form.team_id = props.selectedTeamId;
    form.year = props.year;
    form.month = row?.month ?? quarterMonths.value[0];
    form.performance_plan_id = row?.performance_plan_id ?? null;
    form.issue = row?.issue ?? '';
    form.solution = row?.solution ?? '';
    form.follow_up = row?.follow_up ?? '';
    form.pic = row?.pic ?? '';
    form.deadline = row?.deadline ?? '';
    form.status = row?.status ?? 'open';
    form.evidence_url = row?.evidence_url ?? '';
    dialogOpen.value = true;
}

function save() {
    const options = { preserveScroll: true, onSuccess: () => { dialogOpen.value = false; } };
    if (editing.value) form.put(route('team-issues.update', editing.value.id), options);
    else form.post(route('team-issues.store'), options);
}

const removing = ref<TeamIssueRow | null>(null);
function remove() {
    if (!removing.value) return;
    router.delete(route('team-issues.destroy', removing.value.id), { preserveScroll: true, onFinish: () => { removing.value = null; } });
}

// ── copy for the quarterly Excel ─────────────────────────────────────────────
const copied = ref(false);
async function copyForExcel() {
    const cell = (v: string | null) => (v ?? '').replace(/[\t\r\n]+/g, ' ');
    const rows = props.issues.map((i) => [MONTHS[i.month - 1], i.issue, i.solution, i.follow_up, i.pic, dateLabel(i.deadline), STATUS[i.status], i.evidence_url].map(cell).join('\t'));
    await navigator.clipboard.writeText(['Bulan', 'Kendala yang dihadapi', 'Solusi yang sudah dilakukan', 'Rencana Tindak Lanjut', 'PIC Tindak Lanjut', 'Batas Waktu', 'Status', 'Link Bukti Dukung'].join('\t') + '\n' + rows.join('\n'));
    copied.value = true;
    setTimeout(() => { copied.value = false; }, 2500);
}
</script>

<template>
    <Head title="Kendala Bulanan" />
    <AppLayout>
        <template #title>Kendala Bulanan</template>

        <div class="mb-4 flex flex-wrap items-end gap-3">
            <div class="w-72">
                <Label class="mb-1 block text-xs text-gray-600">Tim kerja</Label>
                <SearchableSelect :model-value="selectedTeamId" :options="teamOptions" placeholder="Pilih tim..." search-placeholder="Cari tim..." @update:model-value="pickTeam" />
            </div>
            <div class="flex items-center gap-1 rounded-lg border bg-white p-1">
                <Button variant="ghost" size="icon" aria-label="Tahun sebelumnya" @click="shiftYear(-1)"><ChevronLeft class="h-4 w-4" /></Button>
                <span class="w-12 text-center text-sm font-medium tabular-nums">{{ year }}</span>
                <Button variant="ghost" size="icon" aria-label="Tahun berikutnya" @click="shiftYear(1)"><ChevronRight class="h-4 w-4" /></Button>
            </div>
            <nav class="inline-flex rounded-lg border bg-white p-1" aria-label="Triwulan">
                <button
                    v-for="q in 4" :key="q" type="button" :aria-current="quarter === q ? 'page' : undefined"
                    :class="['rounded-md px-3 py-1.5 text-sm font-medium transition-colors duration-150', quarter === q ? 'bg-primary text-primary-foreground' : 'text-gray-700 hover:bg-gray-100']"
                    @click="go({ quarter: q })"
                >TW {{ q }}</button>
            </nav>
            <div class="ml-auto flex gap-2">
                <Button variant="outline" :disabled="!issues.length" @click="copyForExcel"><ClipboardCopy class="mr-1.5 h-4 w-4" />{{ copied ? 'Tersalin' : 'Salin untuk Excel' }}</Button>
                <Button v-if="canManage" @click="openForm(null)"><Plus class="mr-1.5 h-4 w-4" />Tambah kendala</Button>
            </div>
        </div>

        <p class="mb-3 text-sm text-gray-700">
            Triwulan {{ quarter }} {{ year }}: {{ issues.length }} kendala<span v-if="issues.length">, {{ openCount }} belum selesai</span>.
            <span v-if="!canManage" class="text-gray-600">Hanya PJ tim yang mengisi halaman ini.</span>
        </p>

        <div v-if="!selectedTeamId" class="rounded-lg border bg-white p-8 text-center text-sm text-gray-600">Anda belum terdaftar di tim kerja mana pun.</div>
        <div v-else-if="!issues.length" class="rounded-lg border bg-white p-8 text-center text-sm text-gray-600">
            Belum ada kendala di triwulan ini.
            <span v-if="canManage">Tekan "Tambah kendala" untuk mencatat masalah bulan ini.</span>
        </div>
        <div v-else class="overflow-x-auto rounded-lg border bg-white">
            <table class="w-full min-w-[60rem] text-sm">
                <thead class="bg-gray-50 text-left text-xs text-gray-700">
                    <tr>
                        <th class="px-3 py-2">Bulan</th><th class="px-3 py-2">Kendala yang dihadapi</th><th class="px-3 py-2">Solusi yang sudah dilakukan</th>
                        <th class="px-3 py-2">Rencana tindak lanjut</th><th class="px-3 py-2">PIC</th><th class="px-3 py-2">Batas waktu</th><th class="px-3 py-2">Status</th><th class="px-3 py-2">Bukti</th>
                        <th v-if="canManage" class="px-3 py-2"><span class="sr-only">Aksi</span></th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr v-for="row in issues" :key="row.id" class="align-top">
                        <td class="whitespace-nowrap px-3 py-3 font-medium">{{ MONTHS[row.month - 1] }}</td>
                        <td class="max-w-xs whitespace-pre-line px-3 py-3">
                            {{ row.issue }}
                            <span v-if="row.rk_label" class="mt-1 block text-xs text-gray-600">RK: {{ row.rk_label }}</span>
                        </td>
                        <td class="max-w-xs whitespace-pre-line px-3 py-3">{{ row.solution || '–' }}</td>
                        <td class="max-w-xs whitespace-pre-line px-3 py-3">{{ row.follow_up || '–' }}</td>
                        <td class="px-3 py-3">{{ row.pic || '–' }}</td>
                        <td class="whitespace-nowrap px-3 py-3">{{ dateLabel(row.deadline) || '–' }}</td>
                        <td class="px-3 py-3"><Badge variant="secondary" :class="STATUS_TONE[row.status]">{{ STATUS[row.status] }}</Badge></td>
                        <td class="px-3 py-3"><a v-if="row.evidence_url" :href="row.evidence_url" target="_blank" rel="noopener" class="text-primary underline">Lihat</a><span v-else>–</span></td>
                        <td v-if="canManage" class="whitespace-nowrap px-3 py-3 text-right">
                            <Button variant="ghost" size="icon" aria-label="Ubah kendala" @click="openForm(row)"><Pencil class="h-4 w-4" /></Button>
                            <Button variant="ghost" size="icon" aria-label="Hapus kendala" @click="removing = row"><Trash2 class="h-4 w-4 text-red-600" /></Button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <FormDialog :open="dialogOpen" :title="editing ? 'Ubah kendala' : 'Tambah kendala'" description="Satu kendala satu catatan. Masalah yang sama di beberapa bulan ditulis di bulan ia muncul pertama, lalu diperbarui statusnya." :processing="form.processing" @update:open="dialogOpen = $event" @submit="save">
            <div class="grid grid-cols-2 gap-3">
                <div class="space-y-1.5">
                    <Label>Bulan</Label>
                    <Select :model-value="String(form.month)" @update:model-value="(v) => (form.month = Number(v))">
                        <SelectTrigger class="w-full"><SelectValue /></SelectTrigger>
                        <SelectContent><SelectItem v-for="m in quarterMonths" :key="m" :value="String(m)">{{ MONTHS[m - 1] }}</SelectItem></SelectContent>
                    </Select>
                    <InputError :message="form.errors.month" />
                </div>
                <div class="space-y-1.5">
                    <Label>Status</Label>
                    <Select v-model="form.status">
                        <SelectTrigger class="w-full"><SelectValue /></SelectTrigger>
                        <SelectContent><SelectItem v-for="(label, key) in STATUS" :key="key" :value="key">{{ label }}</SelectItem></SelectContent>
                    </Select>
                    <InputError :message="form.errors.status" />
                </div>
            </div>
            <div v-if="rkOptions?.length" class="space-y-1.5">
                <Label>RK (opsional)</Label>
                <SearchableSelect :model-value="form.performance_plan_id" :options="rkOptions" placeholder="Kendala tim (tanpa RK)" search-placeholder="Cari RK atau projek..." empty-label="— Kendala tim (tanpa RK) —" @update:model-value="(v) => (form.performance_plan_id = v as number | null)" />
                <p class="text-xs text-gray-600">Bila dipilih, kendala ini tampil di baris RK tersebut pada Tabel Rapat Bulanan dan Unduh Excel bulanan.</p>
                <InputError :message="form.errors.performance_plan_id" />
            </div>
            <div class="space-y-1.5"><Label for="ti-issue">Kendala yang dihadapi</Label><Textarea id="ti-issue" v-model="form.issue" :rows="3" required /><InputError :message="form.errors.issue" /></div>
            <div class="space-y-1.5"><Label for="ti-solution">Solusi yang sudah dilakukan</Label><Textarea id="ti-solution" v-model="form.solution" :rows="2" /><InputError :message="form.errors.solution" /></div>
            <div class="space-y-1.5"><Label for="ti-follow">Rencana tindak lanjut</Label><Textarea id="ti-follow" v-model="form.follow_up" :rows="2" /><InputError :message="form.errors.follow_up" /></div>
            <div class="grid grid-cols-2 gap-3">
                <div class="space-y-1.5"><Label for="ti-pic">PIC tindak lanjut</Label><Input id="ti-pic" v-model="form.pic" /><InputError :message="form.errors.pic" /></div>
                <div class="space-y-1.5"><Label for="ti-deadline">Batas waktu</Label><Input id="ti-deadline" v-model="form.deadline" type="date" /><InputError :message="form.errors.deadline" /></div>
            </div>
            <div class="space-y-1.5"><Label for="ti-evidence">Link bukti dukung</Label><Input id="ti-evidence" v-model="form.evidence_url" /><InputError :message="form.errors.evidence_url" /></div>
        </FormDialog>

        <ConfirmDialog :open="removing !== null" title="Hapus kendala ini?" description="Catatan kendala ini dihapus permanen." confirm-label="Hapus" variant="destructive" @update:open="(v: boolean) => { if (!v) removing = null; }" @confirm="remove" />
    </AppLayout>
</template>
