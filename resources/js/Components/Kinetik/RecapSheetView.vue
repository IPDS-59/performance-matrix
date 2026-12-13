<script setup lang="ts">
import { computed } from 'vue';
import type { RecapExport } from '@/types';
import { buildRecapSheet, sheetCells, type SheetRecap } from '@/composables/useRecapExport';
import { formatNumber } from '@/composables/useNumber';

/**
 * The recap as the old Rapat Mingguan sheet, on the page: the same rows and merged blocks as "Unduh Excel"
 * (buildRecapSheet), so what the meeting reads here is what the file holds. `columns` keeps only those sheet columns.
 */
const props = defineProps<{
    data: RecapExport;
    columns?: string[];
}>();
const emit = defineEmits<{ 'open-row': [recap: SheetRecap] }>();

const sheet = computed(() => buildRecapSheet(props.data));
const CLICKABLE = ['Rencana Kinerja', 'Uraian'];
/** The RK a body cell opens, or null; body row r is sheet row r + 1. */
const recapOf = (r: number, col: number): SheetRecap | null =>
    CLICKABLE.includes(String(header.value[col] ?? '')) ? (sheet.value.rowRecaps?.[r + 1] ?? null) : null;
const header = computed(() => sheet.value.rows[0] ?? []);
const headerCols = computed(() => header.value.map((name, col) => ({ name, col })).filter(h => shown(h.col)));
const shown = (col: number) => !props.columns || props.columns.includes(String(header.value[col] ?? ''));
// A merged cell keeps its column, so dropping columns leaves every rowspan intact.
const body = computed(() => sheetCells(sheet.value).slice(1).map(cells => cells.filter(c => shown(c.col))));

const WIDE = ['Uraian', 'Permasalahan', 'Solusi', 'Rencana Tindak Lanjut'];
// Fixed widths, so long names wrap like in the sheet and the Uraian stays in view.
const widthOf = (col: number) => {
    const name = String(header.value[col] ?? '');
    if (name === 'No' || name === '#') return 'w-10 min-w-10';
    if (WIDE.includes(name)) return 'w-[24rem] min-w-[24rem] max-w-[24rem]';
    if (name === 'Rencana Kinerja') return 'w-[15rem] min-w-[15rem] max-w-[15rem]';
    if (name === 'Tim PJK' || name === 'Projek') return 'w-[11rem] min-w-[11rem] max-w-[11rem]';
    return 'w-[6.5rem] min-w-[6.5rem] max-w-[6.5rem]';
};
// Number columns get a right-aligned header, so the label sits over its figures.
const numeric = computed(() => new Set(body.value.flatMap(cells => cells.filter(c => typeof c.value === 'number').map(c => c.col))));
const urls = (value: unknown) => (typeof value === 'string' ? value.split('\n').filter(v => /^https?:\/\//.test(v)) : []);
const show = (value: unknown) => (typeof value === 'number' ? formatNumber(value) : (value ?? ''));
</script>

<template>
    <div class="max-h-[75vh] overflow-auto rounded-md border bg-white">
        <table class="min-w-max border-separate border-spacing-0 text-xs">
            <thead>
                <tr>
                    <th v-for="h in headerCols" :key="h.col" scope="col"
                        :class="['sticky top-0 z-10 border-b border-r bg-gray-100 px-2 py-2 align-bottom font-semibold text-gray-700', numeric.has(h.col) ? 'text-right' : 'text-left', widthOf(h.col)]">
                        {{ h.name }}
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="(cells, r) in body" :key="r">
                    <td v-for="cell in cells" :key="cell.col" :rowspan="cell.rowspan"
                        :class="['border-b border-r px-2 py-1.5 align-top', r > 0 && (cells[0]?.col ?? 2) <= 1 ? 'border-t border-t-gray-400' : '', widthOf(cell.col), typeof cell.value === 'number' ? 'text-right tabular-nums' : 'whitespace-pre-line']">
                        <template v-if="urls(cell.value).length">
                            <a v-for="(url, i) in urls(cell.value)" :key="i" :href="url" target="_blank" rel="noopener noreferrer" class="block text-blue-700 underline">Tautan {{ urls(cell.value).length > 1 ? i + 1 : '' }}</a>
                        </template>
                        <button v-else-if="cell.value !== null && recapOf(r, cell.col) !== null" type="button"
                            class="w-full whitespace-pre-line rounded-sm text-left text-gray-900 underline decoration-gray-400 decoration-dotted underline-offset-2 hover:text-blue-800 hover:decoration-blue-800 hover:decoration-solid focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700"
                            title="Lihat ringkasan lengkap RK ini" @click="emit('open-row', recapOf(r, cell.col) as SheetRecap)">{{ show(cell.value) }}</button>
                        <template v-else>{{ show(cell.value) }}</template>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
