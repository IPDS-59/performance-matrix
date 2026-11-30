<script setup lang="ts">
import { computed } from 'vue';
import type { RecapExport } from '@/types';
import { buildRecapSheet, sheetCells } from '@/composables/useRecapExport';
import { formatNumber } from '@/composables/useNumber';

/**
 * The recap as the old Rapat Mingguan sheet, on the page: the same rows, columns and merged blocks as "Unduh Excel"
 * (buildRecapSheet), so what the meeting reads here is what the file holds.
 */
const props = defineProps<{ data: RecapExport }>();

const sheet = computed(() => buildRecapSheet(props.data));
const header = computed(() => sheet.value.rows[0] ?? []);
const body = computed(() => sheetCells(sheet.value).slice(1));

const WIDE = ['Uraian', 'Permasalahan', 'Solusi', 'Rencana Tindak Lanjut'];
// Fixed widths, so long names wrap like in the sheet and the Uraian stays in view.
const widthOf = (col: number) => {
    const name = String(header.value[col] ?? '');
    if (name === 'No') return 'w-10 min-w-10';
    if (WIDE.includes(name)) return 'w-[24rem] min-w-[24rem] max-w-[24rem]';
    if (name === 'Rencana Kinerja') return 'w-[15rem] min-w-[15rem] max-w-[15rem]';
    if (name === 'Tim PJK' || name === 'Projek') return 'w-[11rem] min-w-[11rem] max-w-[11rem]';
    return 'w-[6.5rem] min-w-[6.5rem] max-w-[6.5rem]';
};
const urls = (value: unknown) => (typeof value === 'string' ? value.split('\n').filter(v => /^https?:\/\//.test(v)) : []);
const show = (value: unknown) => (typeof value === 'number' ? formatNumber(value) : (value ?? ''));
</script>

<template>
    <div class="max-h-[75vh] overflow-auto rounded-md border bg-white">
        <table class="min-w-max border-separate border-spacing-0 text-xs">
            <thead>
                <tr>
                    <th v-for="(name, col) in header" :key="col" scope="col"
                        :class="['sticky top-0 z-10 border-b border-r bg-gray-100 px-2 py-2 text-left align-bottom font-semibold text-gray-700', widthOf(col)]">
                        {{ name }}
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="(cells, r) in body" :key="r">
                    <td v-for="cell in cells" :key="cell.col" :rowspan="cell.rowspan"
                        :class="['border-b border-r px-2 py-1.5 align-top', widthOf(cell.col), typeof cell.value === 'number' ? 'text-right tabular-nums' : 'whitespace-pre-line']">
                        <template v-if="urls(cell.value).length">
                            <a v-for="(url, i) in urls(cell.value)" :key="i" :href="url" target="_blank" rel="noopener noreferrer" class="block text-blue-700 underline">Tautan {{ urls(cell.value).length > 1 ? i + 1 : '' }}</a>
                        </template>
                        <template v-else>{{ show(cell.value) }}</template>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
