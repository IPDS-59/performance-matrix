<script setup lang="ts">
import AppLayout from '@/Layouts/AppLayout.vue';
import RecapPeriodSwitch from '@/Components/Kinetik/RecapPeriodSwitch.vue';
import RecapToolbar from '@/Components/Kinetik/RecapToolbar.vue';
import MemberCompletenessCard from '@/Components/Kinetik/MemberCompletenessCard.vue';
import RkPicker from '@/Components/Kinetik/RkPicker.vue';
import RkRecapPanel from '@/Components/Kinetik/RkRecapPanel.vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import type { MemberCompleteness, PeriodRow, RecapSegment, RkPanel, TeamOption, TeamRecapEvidence, TeamWeekPlan } from '@/types';
import TeamMeetingTable from '@/Components/Kinetik/TeamMeetingTable.vue';
import MeetingResultTable from '@/Components/Kinetik/MeetingResultTable.vue';
import RecapPeriodTable from '@/Components/Kinetik/RecapPeriodTable.vue';
import { ChevronLeft, ChevronRight } from 'lucide-vue-next';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/Components/ui/select';
import { ExternalLink, Trash2 } from 'lucide-vue-next';
import InputError from '@/Components/InputError.vue';
import { useRecapExport, writtenPanels } from '@/composables/useRecapExport';
import RecapSheetTab from '@/Components/Kinetik/RecapSheetTab.vue';
import { shiftIsoDate, useDateFormat } from '@/composables/useDateFormat';
import { evidenceTypeLabel, useRecapEvidence } from '@/composables/useRkRecap';

const props = defineProps<{
    teams: TeamOption[];
    selectedTeamId: number | null;
    view: 'months' | 'weeks' | 'detail';
    periods: PeriodRow[];
    year: number;
    month: number | null;
    panels: RkPanel[];
    evidences: TeamRecapEvidence[];
    weekStart: string;
    weekEnd: string;
    prevWeek: string;
    nextWeek: string;
    canManage: boolean;
    currentEmployeeId: number | null;
    members: MemberCompleteness[];
    plans: TeamWeekPlan[];
    lastPlans?: TeamWeekPlan[];
    lastWeekStart?: string;
    lastWeekEnd?: string;
    noPlan?: { last: Array<{ employee_id: number; name: string }>; this: Array<{ employee_id: number; name: string }> };
    /** A plain member of the team: the results of the meeting only. */
    memberView?: boolean;
    results?: RecapSegment[];
}>();

const { formatWeekRange } = useDateFormat();
const { exporting, download } = useRecapExport();
const evidence = useRecapEvidence(() => ({ teamId: props.selectedTeamId, weekStart: props.weekStart }));

function navigate(params: Record<string, string | number>) {
    router.get(route('team-recap.weekly'), { team: props.selectedTeamId ?? undefined, week: props.weekStart, ...params }, { preserveState: false });
}
// The previous or next week, without going back to the list of weeks.
const shiftWeek = (delta: number) => navigate({ week: shiftIsoDate(props.weekStart, delta * 7) });

const MONTHS = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
const monthName = computed(() => `${MONTHS[(props.month ?? 1) - 1]} ${props.year}`);
const go = (query: Record<string, string | number | undefined>) => router.get(route('team-recap.weekly'), { team: props.selectedTeamId ?? undefined, ...query }, { preserveState: false });
const openMonth = (m: number | string) => go({ year: props.year, month: m });
const openWeek = (w: number | string) => go({ week: w });
const toMonths = () => go({ year: props.year });
const toWeeks = () => go({ year: props.year, month: props.month ?? undefined });
const shiftYear = (delta: number) => go({ year: props.year + delta });
// The previous or next month's weeks, without going back to the list of months.
const shiftMonth = (delta: number) => {
    const index = props.year * 12 + (props.month ?? 1) - 1 + delta;
    go({ year: Math.floor(index / 12), month: (index % 12) + 1 });
};

// The head (not the PJ of this team) reads only the RKs the PJ has written about, like a member.
const headOnly = computed(() => usePage().props.auth.user.role === 'head' && !props.canManage);
const shownPanels = computed(() => (headOnly.value ? writtenPanels(props.panels, props.results ?? []) : props.panels));
const selected = ref<number | null>(shownPanels.value[0]?.performance_plan_id ?? null);
const panel = computed(() => shownPanels.value.find(p => p.performance_plan_id === selected.value) ?? shownPanels.value[0] ?? null);
// Only the PJ writes for the RK.
const canEdit = computed(() => props.canManage);

// "Isi per RK" is where the PJ writes; "Tabel Rapat Mingguan" reads the week as the Rapat Mingguan sheet, the same as "Unduh Excel".
const tab = ref<'isi' | 'lembar'>('isi');
const teamName = computed(() => props.teams.find(t => t.id === props.selectedTeamId)?.name ?? '');
</script>

<template>
    <Head title="Rekap Tim" />
    <AppLayout>
        <template #title>Rekap Tim (Mingguan)</template>

        <RecapPeriodSwitch current="weekly" :team-id="selectedTeamId" />

        <div v-if="!teams.length" class="rounded-md border border-yellow-200 bg-yellow-50 p-6 text-center text-sm text-yellow-800">
            Anda belum tergabung dalam tim mana pun.
        </div>

        <template v-else>
            <template v-if="view !== 'detail'">
                <div class="mb-4 flex flex-wrap items-center gap-3 rounded-lg border bg-white p-3">
                    <Select :model-value="selectedTeamId != null ? String(selectedTeamId) : undefined" @update:model-value="(v) => go({ team: Number(v), year })">
                        <SelectTrigger class="w-full sm:w-auto sm:min-w-[16rem]" aria-label="Pilih tim"><SelectValue placeholder="Pilih tim" /></SelectTrigger>
                        <SelectContent><SelectItem v-for="t in teams" :key="t.id" :value="String(t.id)">{{ t.name }}</SelectItem></SelectContent>
                    </Select>
                    <template v-if="view === 'months'">
                        <div class="flex items-center rounded-md border">
                            <Button variant="ghost" size="icon" class="h-9 w-9" aria-label="Tahun sebelumnya" @click="shiftYear(-1)"><ChevronLeft class="h-4 w-4" /></Button>
                            <span class="min-w-24 px-2 text-center text-sm font-semibold tabular-nums">{{ year }}</span>
                            <Button variant="ghost" size="icon" class="h-9 w-9" aria-label="Tahun berikutnya" @click="shiftYear(1)"><ChevronRight class="h-4 w-4" /></Button>
                        </div>
                        <p class="text-sm text-gray-600">Pilih bulan, lalu pilih minggunya.</p>
                    </template>
                    <template v-else>
                        <Button variant="ghost" size="sm" @click="toMonths"><ChevronLeft class="mr-1 h-4 w-4" aria-hidden="true" /> Semua bulan {{ year }}</Button>
                        <div class="flex items-center rounded-md border">
                            <Button variant="ghost" size="icon" class="h-9 w-9" aria-label="Bulan sebelumnya" @click="shiftMonth(-1)"><ChevronLeft class="h-4 w-4" /></Button>
                            <h2 class="px-2 text-lg font-semibold tabular-nums">{{ monthName }}</h2>
                            <Button variant="ghost" size="icon" class="h-9 w-9" aria-label="Bulan berikutnya" @click="shiftMonth(1)"><ChevronRight class="h-4 w-4" /></Button>
                        </div>
                    </template>
                </div>
                <RecapPeriodTable v-if="selectedTeamId && view === 'months'" :rows="periods" period-label="Bulan" @open="openMonth" />
                <RecapPeriodTable v-else-if="selectedTeamId" :rows="periods" period-label="Minggu" @open="openWeek" />
            </template>

            <template v-else>
            <div class="mb-3 flex flex-wrap items-center gap-2">
                <Button variant="ghost" size="sm" class="-ml-2" @click="toWeeks"><ChevronLeft class="mr-1 h-4 w-4" aria-hidden="true" /> Minggu di {{ monthName }}</Button>
                <div class="flex items-center rounded-md border bg-white">
                    <Button variant="ghost" size="icon" class="h-9 w-9" aria-label="Minggu sebelumnya" @click="shiftWeek(-1)"><ChevronLeft class="h-4 w-4" /></Button>
                    <h2 class="px-2 text-lg font-semibold tabular-nums">{{ formatWeekRange(weekStart, weekEnd) }}</h2>
                    <Button variant="ghost" size="icon" class="h-9 w-9" aria-label="Minggu berikutnya" @click="shiftWeek(1)"><ChevronRight class="h-4 w-4" /></Button>
                </div>
            </div>
            <RecapToolbar
                :teams="teams"
                :selected-team-id="selectedTeamId"
                :period-label="formatWeekRange(weekStart, weekEnd)"
                :exporting="exporting"
                hide-period-nav
                @change-team="navigate({ team: $event })"
                @export="download({ period_type: 'week', week: weekStart }, `Rapat Mingguan ${weekStart}.xlsx`)"
            />

            <!-- The meeting in one page: the parafrase first (it is what the meeting is for), then the two tables of the week, each one can be folded. -->
            <MeetingResultTable v-if="selectedTeamId && memberView" title="Hasil rapat mingguan" :segments="results ?? []" />

            <template v-else-if="selectedTeamId">
                <div class="mb-4 inline-flex rounded-lg border bg-white p-1" role="tablist" aria-label="Tampilan parafrase">
                    <button type="button" role="tab" :aria-selected="tab === 'isi'" :class="['rounded-md px-3 py-1.5 text-sm font-medium', tab === 'isi' ? 'bg-primary text-primary-foreground' : 'text-gray-700']" @click="tab = 'isi'">Isi per RK</button>
                    <button type="button" role="tab" :aria-selected="tab === 'lembar'" :class="['rounded-md px-3 py-1.5 text-sm font-medium', tab === 'lembar' ? 'bg-primary text-primary-foreground' : 'text-gray-700']" @click="tab = 'lembar'">Tabel Rapat Mingguan</button>
                </div>

                <RecapSheetTab v-if="tab === 'lembar'" title="Tabel Rapat Mingguan" period-type="week" :period-label="formatWeekRange(weekStart, weekEnd)" :team-name="teamName" :results="results ?? []" :week-start="weekStart" :evidences="evidences" :panels="panels" :written-only="headOnly" empty-text="Belum ada parafrase PJ untuk minggu ini." />

                <template v-else>
                    <p v-if="!shownPanels.length" class="mb-6 rounded-md border border-dashed border-gray-200 bg-gray-50 py-10 text-center text-sm text-gray-600">{{ headOnly && panels.length ? 'PJ belum menulis hasil rapat untuk periode ini.' : 'Tim ini belum punya RK.' }}</p>
                    <template v-else-if="panel">
                        <RkPicker v-model="selected" :panels="shownPanels" />
                        <RkRecapPanel class="mb-4" :panel="panel" :team-id="selectedTeamId" period-type="week" :period-start="weekStart" :can-edit="canEdit" />
                    </template>
                </template>

                <div class="mb-6 space-y-3">
                    <TeamMeetingTable title="Realisasi minggu lalu" :range="formatWeekRange(lastWeekStart ?? '', lastWeekEnd ?? '')" :plans="lastPlans ?? []" :no-plan="noPlan?.last ?? []" :can-edit="canManage" :week="lastWeekStart ?? weekStart" />
                    <TeamMeetingTable title="Rencana minggu ini" :range="formatWeekRange(weekStart, weekEnd)" :plans="plans" :no-plan="noPlan?.this ?? []" :can-edit="canManage" :week="weekStart" />
                    <MemberCompletenessCard :members="members" />
                </div>
            </template>

            <!-- Bukti Dukung Rapat -->
            <div v-if="selectedTeamId" id="bukti-rapat" class="scroll-mt-4">
                <div class="mb-3 flex items-center justify-between">
                    <h2 class="text-sm font-semibold text-gray-700">Bukti Dukung Rapat</h2>
                    <Button v-if="canManage" size="sm" variant="outline" @click="evidence.show.value = !evidence.show.value">
                        {{ evidence.show.value ? 'Tutup' : 'Tambah Bukti' }}
                    </Button>
                    <span v-else class="text-xs text-gray-600">Hanya PJ yang dapat menambah bukti</span>
                </div>

                <form v-if="canManage && evidence.show.value" class="mb-4 space-y-3 rounded-md border bg-white p-4" @submit.prevent="evidence.submit">
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <Label for="ev-type">Jenis</Label>
                            <Select v-model="evidence.form.value.type">
                                <SelectTrigger id="ev-type" class="mt-1 w-full"><SelectValue /></SelectTrigger>
                                <SelectContent>
                                    <SelectItem v-for="(label, type) in evidenceTypeLabel" :key="type" :value="type">{{ label }}</SelectItem>
                                </SelectContent>
                            </Select>
                        </div>
                        <div>
                            <Label for="ev-title">Judul</Label>
                            <Input id="ev-title" v-model="evidence.form.value.title" class="mt-1" placeholder="Rapat koordinasi..." />
                        </div>
                    </div>
                    <div>
                        <Label for="ev-url">URL Bukti Dukung <span class="text-red-500">*</span></Label>
                        <Input id="ev-url" v-model="evidence.form.value.url" type="url" class="mt-1" placeholder="https://..." />
                        <InputError :message="evidence.form.value.errors.url" />
                    </div>
                    <div class="flex justify-end">
                        <Button type="submit" size="sm" :disabled="evidence.form.value.processing">Simpan Bukti</Button>
                    </div>
                </form>

                <div v-if="!evidences.length" class="rounded-md border border-dashed border-gray-200 bg-gray-50 py-8 text-center text-sm text-gray-600">
                    Belum ada bukti dukung untuk minggu ini.
                </div>
                <ul v-else class="divide-y divide-gray-100 overflow-hidden rounded-md border bg-white">
                    <li v-for="ev in evidences" :key="ev.id" class="flex items-center justify-between gap-3 px-4 py-3">
                        <div class="min-w-0">
                            <span class="rounded-full bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-600">{{ evidenceTypeLabel[ev.type] ?? ev.type }}</span>
                            <span class="ml-2 text-sm text-gray-800">{{ ev.title || '—' }}</span>
                        </div>
                        <div class="flex shrink-0 items-center gap-3">
                            <a :href="ev.url" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1 text-xs text-primary hover:underline">
                                Buka <ExternalLink class="h-3 w-3" />
                            </a>
                            <button v-if="canManage" type="button" class="text-gray-400 hover:text-red-600" title="Hapus" aria-label="Hapus bukti" @click="evidence.remove(ev.id)">
                                <Trash2 class="h-4 w-4" />
                            </button>
                        </div>
                    </li>
                </ul>
            </div>
            </template>
        </template>
    </AppLayout>
</template>
