<script setup lang="ts">
import { computed } from 'vue';
import { Button } from '@/Components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/Components/ui/dialog';
import { monthCells, uraianOf, type SheetRecap } from '@/composables/useRecapExport';
import { withUnit } from '@/composables/useAchievement';
import { formatNumber } from '@/composables/useNumber';

/**
 * Everything the meeting sheet holds for one RK, opened from the short table: the same values as the "Unduh Excel"
 * row (monthCells, uraianOf). "Detail" opens the members' kegiatan, offered only when the page has the RK panels.
 */
const props = defineProps<{
    recap: SheetRecap | null;
    teamName: string;
    periodType: 'week' | 'month';
    periodLabel: string;
    canDetail: boolean;
}>();
const emit = defineEmits<{ close: []; detail: [planId: number] }>();

const percent = (v: number | null | undefined) => (v == null ? '–' : `${formatNumber(v)}%`);
const fields = computed(() => {
    const row = props.recap?.row;
    if (!row) return [];
    const [deadline, issue, solution, followUp] = props.periodType === 'month' ? monthCells(row) : [null, row.kendala_aggregated ?? null, null, null];
    return [
        { label: 'Tim PJK', value: props.teamName },
        { label: 'Projek', value: props.recap?.project },
        { label: 'Rencana Kinerja', value: row.rk_description },
        { label: 'Target', value: withUnit(row.target, row.target_unit) },
        { label: 'Realisasi', value: withUnit(row.realization, row.target_unit) },
        { label: 'Capaian Kinerja', value: percent(row.achievement) },
        ...(props.periodType === 'month' ? [{ label: 'Deadline', value: deadline }] : []),
        { label: 'Permasalahan', value: issue },
        ...(props.periodType === 'month' ? [{ label: 'Solusi', value: solution }, { label: 'Rencana Tindak Lanjut', value: followUp }] : []),
    ];
});
</script>

<template>
    <Dialog :open="recap !== null" @update:open="(v: boolean) => { if (!v) emit('close'); }">
        <DialogContent v-if="recap" class="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
            <DialogHeader>
                <DialogTitle class="pr-8">{{ recap.row.rk_description }}</DialogTitle>
                <DialogDescription>{{ periodLabel }}</DialogDescription>
            </DialogHeader>

            <dl class="grid grid-cols-1 gap-x-6 gap-y-3 text-sm sm:grid-cols-[11rem_1fr]">
                <template v-for="f in fields.slice(0, 3)" :key="f.label">
                    <dt class="font-medium text-gray-600">{{ f.label }}</dt>
                    <dd class="whitespace-pre-line text-gray-900">{{ f.value || '–' }}</dd>
                </template>
                <dt class="font-medium text-gray-600">Uraian</dt>
                <dd>
                    <ol v-if="recap.row.entries?.length" class="divide-y rounded-md border">
                        <li v-for="e in recap.row.entries" :key="e.position" class="space-y-0.5 px-3 py-2">
                            <p class="whitespace-pre-line text-gray-900">{{ e.paraphrase }}</p>
                            <p class="text-xs tabular-nums text-gray-600">Target {{ withUnit(e.target, e.target_unit) }} · Realisasi {{ withUnit(e.capaian, e.target_unit) }} · Capaian {{ percent(e.achievement) }}</p>
                        </li>
                    </ol>
                    <p v-else class="whitespace-pre-line text-gray-900">{{ uraianOf(recap.row) ?? '–' }}</p>
                </dd>
                <template v-for="f in fields.slice(3)" :key="f.label">
                    <dt class="font-medium text-gray-600">{{ f.label }}</dt>
                    <dd class="whitespace-pre-line text-gray-900 tabular-nums">{{ f.value || '–' }}</dd>
                </template>
            </dl>

            <DialogFooter v-if="canDetail">
                <Button type="button" @click="emit('detail', recap.row.performance_plan_id)">Detail</Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
