<script setup lang="ts">
import { computed } from 'vue';
import { ChevronRight } from 'lucide-vue-next';
import type { RecapExport } from '@/types';
import { buildRecapSheet, sheetCells, type SheetRecap } from '@/composables/useRecapExport';
import { formatNumber } from '@/composables/useNumber';
import { useAchievementColor } from '@/composables/useAchievementColor';

/**
 * The recap as the old Rapat Mingguan sheet, on the page: the same rows and merged blocks as "Unduh Excel"
 * (buildRecapSheet), so what the meeting reads here is what the file holds. `columns` keeps only those sheet columns.
 * A whole row opens its RK's summary (chosen 2026-12-16 over underlined text inside the cells).
 */
const props = defineProps<{
    data: RecapExport;
    columns?: string[];
}>();
const emit = defineEmits<{ 'open-row': [recap: SheetRecap] }>();

const sheet = computed(() => buildRecapSheet(props.data));
/** The RK a body row opens, or null; body row r is sheet row r + 1. */
const recapOf = (r: number): SheetRecap | null => sheet.value.rowRecaps?.[r + 1] ?? null;
const header = computed(() => sheet.value.rows[0] ?? []);
const nameOf = (col: number) => String(header.value[col] ?? '');
const headerCols = computed(() => header.value.map((name, col) => ({ name, col })).filter(h => shown(h.col)));
const shown = (col: number) => !props.columns || props.columns.includes(nameOf(col));
// A merged cell keeps its column, so dropping columns leaves every rowspan intact.
const body = computed(() => sheetCells(sheet.value).slice(1).map(cells => cells.filter(c => shown(c.col))));

// The RK cell spans its entries: it starts a group, gets a line on its right, and stays white when a row is hovered.
const GROUP = ['Tim PJK', 'Projek', 'Rencana Kinerja'];
const startsGroup = (cells: Array<{ col: number }>) => cells.some(c => GROUP.includes(nameOf(c.col)));
// The last row of an RK carries the darker line, under its entries and its merged RK cell alike.
const endsGroup = (r: number) => r < body.value.length - 1 && startsGroup(body.value[r + 1] ?? []);
const WIDE = ['Uraian', 'Permasalahan', 'Solusi', 'Rencana Tindak Lanjut'];
// The Uraian takes the width left over; the others keep theirs, so long names wrap like in the sheet.
const widthOf = (col: number) => {
    const name = nameOf(col);
    if (name === 'No' || name === '#') return 'w-10 min-w-10';
    if (WIDE.includes(name)) return 'min-w-[20rem]';
    if (name === 'Rencana Kinerja') return 'w-[30%] min-w-[16rem]';
    if (name === 'Tim PJK' || name === 'Projek') return 'w-[11rem] min-w-[11rem]';
    return 'w-[7rem] min-w-[7rem]';
};
// Number columns get a right-aligned header, so the label sits over its figures.
const numeric = computed(() => new Set(body.value.flatMap(cells => cells.filter(c => typeof c.value === 'number').map(c => c.col))));
const isAchievement = (col: number) => nameOf(col).startsWith('Capaian');
const { progressVariant } = useAchievementColor();
const urls = (value: unknown) => (typeof value === 'string' ? value.split('\n').filter(v => /^https?:\/\//.test(v)) : []);
const show = (value: unknown) => (typeof value === 'number' ? formatNumber(value) : (value ?? ''));

function open(r: number) {
    const recap = recapOf(r);
    if (recap) emit('open-row', recap);
}
</script>

<template>
    <div class="max-h-[75vh] overflow-auto">
        <table class="w-full border-separate border-spacing-0 text-sm">
            <thead>
                <tr>
                    <th v-for="h in headerCols" :key="h.col" scope="col"
                        :class="['sticky top-0 z-10 border-b bg-gray-50 px-3.5 py-2.5 align-bottom text-xs font-semibold text-gray-600', numeric.has(h.col) ? 'text-right' : 'text-left', widthOf(h.col)]">
                        {{ h.name }}
                    </th>
                    <th scope="col" class="sticky top-0 z-10 w-9 border-b bg-gray-50"><span class="sr-only">Buka</span></th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="(cells, r) in body" :key="r"
                    :class="['group', recapOf(r) ? 'cursor-pointer focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary' : '']"
                    :tabindex="recapOf(r) ? 0 : undefined"
                    :aria-label="recapOf(r) ? `Lihat ringkasan ${recapOf(r)?.row.rk_description ?? 'RK'}` : undefined"
                    @click="open(r)" @keydown.enter="open(r)">
                    <td v-for="cell in cells" :key="cell.col" :rowspan="cell.rowspan"
                        :class="[
                            'border-b px-3.5 py-3 align-top',
                            GROUP.includes(nameOf(cell.col)) ? (r + cell.rowspan < body.length ? 'border-b-gray-300' : '') : endsGroup(r) ? 'border-b-gray-300' : '',
                            GROUP.includes(nameOf(cell.col)) ? 'border-r bg-white font-semibold text-gray-900' : 'group-hover:bg-slate-50',
                            widthOf(cell.col),
                            typeof cell.value === 'number' ? 'text-right tabular-nums whitespace-nowrap' : 'whitespace-pre-line',
                        ]">
                        <template v-if="urls(cell.value).length">
                            <a v-for="(url, i) in urls(cell.value)" :key="i" :href="url" target="_blank" rel="noopener noreferrer" class="block text-blue-700 underline" @click.stop>Tautan {{ urls(cell.value).length > 1 ? i + 1 : '' }}</a>
                        </template>
                        <template v-else-if="isAchievement(cell.col) && typeof cell.value === 'number'">
                            <span :class="['mr-1.5 inline-block h-2 w-2 rounded-full align-[1px]', progressVariant(cell.value)]" aria-hidden="true" />
                            <span class="font-semibold">{{ show(cell.value) }}</span>
                        </template>
                        <template v-else>{{ show(cell.value) }}</template>
                    </td>
                    <td :class="['w-9 border-b py-3 pr-3 align-top text-gray-400 group-hover:bg-slate-50 group-hover:text-primary', endsGroup(r) ? 'border-b-gray-300' : '']">
                        <ChevronRight v-if="recapOf(r)" class="h-4 w-4" aria-hidden="true" />
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
