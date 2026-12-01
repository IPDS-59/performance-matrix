<script setup lang="ts">
import { computed, ref } from 'vue';
import type { RecapExport, RecapSegment, RkPanel, TeamRecapEvidence } from '@/types';
import { paraphrasedOnly } from '@/composables/useRecapExport';
import RecapSheetView from '@/Components/Kinetik/RecapSheetView.vue';
import RkKegiatanDialog from '@/Components/Kinetik/RkKegiatanDialog.vue';

/**
 * "Tabel Rapat Mingguan" / "Tabel Rapat Bulanan": the period's recap of one team laid out like the meeting sheet and the
 * "Unduh Excel" file (buildRecapSheet), one line per paraphrase entry, showing only the RK the PJ has written unless the
 * box is cleared. With the RK panels (sent only to the PJ, the head and admins), an RK or entry opens its members' kegiatan.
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

const openPlan = ref<number | null>(null);
const openPanel = computed(() => (openPlan.value === null ? null : (props.panels ?? []).find(p => p.performance_plan_id === openPlan.value) ?? null));
</script>

<template>
    <section class="mb-6" :aria-label="title">
        <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
            <p class="text-xs text-gray-600">
                Susunan sama dengan "Unduh Excel" (format {{ periodType === 'week' ? 'Rapat Mingguan' : 'Rapat Bulanan' }}). {{ writtenCount }} RK sudah diparafrase PJ.
                <template v-if="panels?.length"> Klik RK atau uraian untuk melihat kegiatan anggota.</template>
            </p>
            <label class="flex items-center gap-2 text-sm text-gray-700">
                <input v-model="onlyWritten" type="checkbox" class="h-4 w-4 rounded border-gray-300" />
                Hanya RK yang sudah diparafrase
            </label>
        </div>
        <p v-if="onlyWritten && !writtenCount" class="rounded-md border border-dashed border-gray-200 bg-gray-50 py-10 text-center text-sm text-gray-600">{{ emptyText }}</p>
        <RecapSheetView v-else :data="data" :clickable="!!panels?.length" @open-rk="openPlan = $event" />
        <RkKegiatanDialog :panel="openPanel" :period-label="periodLabel" @close="openPlan = null" />
    </section>
</template>
