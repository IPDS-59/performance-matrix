<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ArrowDown, ArrowUp, ArrowUpDown } from 'lucide-vue-next';
import type { RkPanel } from '@/types';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/Components/ui/dialog';
import { achievementPercent, periodText, withUnit } from '@/composables/useAchievement';
import { useAchievementColor } from '@/composables/useAchievementColor';
import { useDateFormat } from '@/composables/useDateFormat';
import { formatNumber } from '@/composables/useNumber';

/**
 * The members' kegiatan behind one RK in the period, opened from a line of the meeting table, read only. It is built
 * from the RK panels, which the server sends only to the PJ, the head and admins: a member never gets them.
 * One table row per kegiatan; capaian can be sorted, and then each row names its member since a member's rows split up.
 */
const props = defineProps<{ panel: RkPanel | null; periodLabel: string }>();
const emit = defineEmits<{ close: [] }>();

const { formatDate } = useDateFormat();
const { progressVariant } = useAchievementColor();
const when = (k: { date_start: string; date_end: string }) => periodText({ ...k, time_start: null, time_end: null }, d => formatDate(d, { day: 'numeric', month: 'short' }));

type Sort = 'none' | 'desc' | 'asc';
const sort = ref<Sort>('none');
watch(() => props.panel?.performance_plan_id, () => (sort.value = 'none'));
const nextSort: Record<Sort, Sort> = { none: 'desc', desc: 'asc', asc: 'none' };

const rows = computed(() => (props.panel?.entries ?? []).flatMap(e => e.kegiatan.map(k => ({ member: e.name, memberId: e.employee_id, k, percent: achievementPercent(k.capaian, k.target) }))));
const count = computed(() => rows.value.length);

/** Rows in member order, or by capaian; a kegiatan without realisasi counts as the lowest, so "asc" brings them to the top. */
const shown = computed(() => {
    if (sort.value === 'none') return rows.value;
    const value = (p: number | null) => p ?? -1;
    const dir = sort.value === 'asc' ? 1 : -1;
    return [...rows.value].sort((a, b) => (value(a.percent) - value(b.percent)) * dir);
});
/** In member order a member's name spans their rows; sorted, every row carries the name. */
const span = (i: number) => {
    if (sort.value !== 'none') return 1;
    const row = shown.value[i];
    if (i > 0 && shown.value[i - 1].memberId === row.memberId) return 0;
    let n = 1;
    while (shown.value[i + n]?.memberId === row.memberId) n++;
    return n;
};
const ariaSort = computed(() => ({ none: 'none', desc: 'descending', asc: 'ascending' } as const)[sort.value]);
</script>

<template>
    <Dialog :open="panel !== null" @update:open="(v: boolean) => { if (!v) emit('close'); }">
        <DialogContent v-if="panel" class="max-h-[90vh] overflow-y-auto sm:max-w-5xl">
            <DialogHeader>
                <DialogTitle class="pr-8">Kegiatan anggota: {{ panel.rk_description }}</DialogTitle>
                <DialogDescription>{{ periodLabel }} · {{ count }} kegiatan dari {{ panel.entries.length }} anggota{{ panel.project_name ? ` · ${panel.project_name}` : '' }}. Hanya PJ, pimpinan, dan admin yang melihat rincian ini.</DialogDescription>
            </DialogHeader>

            <p v-if="!count" class="rounded-md border border-dashed bg-gray-50 py-8 text-center text-sm text-gray-600">Belum ada kegiatan anggota untuk RK ini pada periode ini.</p>
            <div v-else class="max-h-[60vh] overflow-auto rounded-lg border">
                <table class="w-full border-separate border-spacing-0 text-sm">
                    <thead class="sticky top-0 z-10 bg-gray-50 text-left text-xs font-semibold text-gray-700">
                        <tr>
                            <th scope="col" class="border-b px-3 py-2">Anggota</th>
                            <th scope="col" class="border-b px-3 py-2">Kegiatan</th>
                            <th scope="col" class="border-b px-3 py-2">Tanggal</th>
                            <th scope="col" class="border-b px-3 py-2 text-right">Target</th>
                            <th scope="col" class="border-b px-3 py-2 text-right">Realisasi</th>
                            <th scope="col" class="border-b px-1 py-1 text-right" :aria-sort="ariaSort">
                                <button type="button" class="inline-flex min-h-8 items-center gap-1 rounded px-2 hover:bg-gray-100" :title="sort === 'none' ? 'Urutkan capaian, tertinggi dulu' : sort === 'desc' ? 'Urutkan capaian, terendah dulu' : 'Kembali ke urutan anggota'" @click="sort = nextSort[sort]">
                                    Capaian
                                    <ArrowDown v-if="sort === 'desc'" class="h-3.5 w-3.5 text-primary" aria-hidden="true" />
                                    <ArrowUp v-else-if="sort === 'asc'" class="h-3.5 w-3.5 text-primary" aria-hidden="true" />
                                    <ArrowUpDown v-else class="h-3.5 w-3.5 text-gray-400" aria-hidden="true" />
                                </button>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(row, i) in shown" :key="row.k.id" class="align-top">
                            <td v-if="span(i)" :rowspan="span(i)" class="min-w-[9rem] border-b border-r bg-gray-50/40 px-3 py-2 font-semibold text-gray-900">{{ row.member }}</td>
                            <td class="min-w-[16rem] border-b px-3 py-2 text-gray-900">
                                {{ row.k.description }}
                                <span v-if="row.k.from_note" class="mt-0.5 block whitespace-pre-line text-xs text-gray-600">{{ row.k.lines.join(' ') }}</span>
                            </td>
                            <td class="whitespace-nowrap border-b px-3 py-2 text-gray-700">{{ when(row.k) }}</td>
                            <td class="whitespace-nowrap border-b px-3 py-2 text-right tabular-nums">{{ withUnit(row.k.target, row.k.unit) }}</td>
                            <td class="whitespace-nowrap border-b px-3 py-2 text-right tabular-nums">{{ withUnit(row.k.capaian, row.k.unit) }}</td>
                            <td class="whitespace-nowrap border-b px-3 py-2 text-right tabular-nums">
                                <template v-if="row.percent !== null">
                                    <span :class="['mr-1.5 inline-block h-2 w-2 rounded-full align-[1px]', progressVariant(row.percent)]" aria-hidden="true" />{{ formatNumber(row.percent) }}%
                                </template>
                                <span v-else-if="row.k.capaian == null" class="rounded-full bg-amber-50 px-2 py-0.5 text-[11px] font-semibold text-amber-700">Belum diisi</span>
                                <template v-else>–</template>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </DialogContent>
    </Dialog>
</template>
