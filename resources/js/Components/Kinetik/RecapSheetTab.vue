<script setup lang="ts">
import { computed, ref } from 'vue';
import type { RecapExport, RecapSegment, RkPanel, TeamRecapEvidence } from '@/types';
import { paraphrasedOnly, type SheetRecap } from '@/composables/useRecapExport';
import RecapSheetView from '@/Components/Kinetik/RecapSheetView.vue';
import RecapRowDialog from '@/Components/Kinetik/RecapRowDialog.vue';
import RkKegiatanDialog from '@/Components/Kinetik/RkKegiatanDialog.vue';

/**
 * "Tabel Rapat Mingguan" / "Tabel Rapat Bulanan": the period's recap of one team in the meeting sheet's rows
 * (buildRecapSheet), one line per paraphrase entry, showing only the RK the PJ has written unless the box is cleared.
 * The page shows the short columns; an RK or entry opens all of the RK's sheet values, and from there, with the RK
 * panels (sent only to the PJ, the head and admins), its members' kegiatan. "Unduh Excel" keeps every column.
 */
const props = defineProps<{
    title: string;
    periodType: 'week' | 'month';
    periodLabel: string;
    teamName: string;
    results: RecapSegment[];
    /** Week only: the Monday, and the bukti rapat for the Notula, Dokumentasi and Daftar Hadir columns. */
    weekStart?: string | null;
    evidences?: TeamRecapEvidence[];
    /** The RK panels with the members' kegiatan; empty for a plain member, who reads the entries only. */
    panels?: RkPanel[];
    emptyText: string;
    /** The head reads only what the PJ wrote: no box to show the RKs without a paraphrase. */
    writtenOnly?: boolean;
}>();

const onlyWritten = ref(true);
const writtenCount = computed(() => paraphrasedOnly(props.results).reduce((n, s) => n + s.rows.length, 0));
const data = computed<RecapExport>(() => {
    const byType = (type: TeamRecapEvidence['type']) => (props.evidences ?? []).filter(e => e.type === type).map(e => e.url);
    return {
        period_type: props.periodType,
        week_start: props.weekStart ?? null,
        teams: [{
            team_name: props.teamName,
            segments: onlyWritten.value ? paraphrasedOnly(props.results) : props.results,
            evidences: props.periodType === 'week' ? { notula: byType('notula'), photo: byType('photo'), attendance: byType('attendance') } : {},
        }],
    };
});

// The page holds one team, so its name heads the table instead of filling a column.
const COLUMNS = ['Rencana Kinerja', 'Uraian', 'Target', 'Realisasi', 'Capaian Kinerja (%)'];
const openRecap = ref<SheetRecap | null>(null);
const canDetail = computed(() => !!openRecap.value && (props.panels ?? []).some(p => p.performance_plan_id === openRecap.value?.row.performance_plan_id));
const openDetail = (planId: number) => { openRecap.value = null; openPlan.value = planId; };

const openPlan = ref<number | null>(null);
const openPanel = computed(() => (openPlan.value === null ? null : (props.panels ?? []).find(p => p.performance_plan_id === openPlan.value) ?? null));
</script>

<template>
    <section class="mb-6" :aria-label="title">
        <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
            <p class="text-xs text-gray-600">
                Klik baris untuk melihat ringkasan lengkap RK-nya<template v-if="panels?.length">, lalu "Detail" untuk kegiatan anggota</template>. "Unduh Excel" tetap memuat semua kolom format {{ periodType === 'week' ? 'Rapat Mingguan' : 'Rapat Bulanan' }}.
            </p>
            <label v-if="!writtenOnly" class="flex items-center gap-2 text-sm text-gray-700">
                <input v-model="onlyWritten" type="checkbox" class="h-4 w-4 rounded border-gray-300" />
                Hanya RK yang sudah diparafrase
            </label>
        </div>
        <p v-if="onlyWritten && !writtenCount" class="rounded-md border border-dashed border-gray-200 bg-gray-50 py-10 text-center text-sm text-gray-600">{{ emptyText }}</p>
        <div v-else class="overflow-hidden rounded-lg border bg-white">
            <div class="flex flex-wrap items-baseline justify-between gap-2 border-b px-4 py-3">
                <h3 class="text-sm font-semibold text-gray-900">{{ teamName }}</h3>
                <span class="text-sm text-gray-600">{{ periodLabel }} · {{ writtenCount }} RK sudah diparafrase</span>
            </div>
            <RecapSheetView :data="data" :columns="COLUMNS" @open-row="openRecap = $event" />
        </div>
        <RecapRowDialog :recap="openRecap" :team-name="teamName" :period-type="periodType" :period-label="periodLabel" :can-detail="canDetail" @close="openRecap = null" @detail="openDetail" />
        <RkKegiatanDialog :panel="openPanel" :period-label="periodLabel" @close="openPlan = null" />
    </section>
</template>
