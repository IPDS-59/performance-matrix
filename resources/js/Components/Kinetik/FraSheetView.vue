<script setup lang="ts">
import { computed } from 'vue';
import { Eye, Pencil } from 'lucide-vue-next';
import type { FraAnalysisFields, FraIndicatorRow, FraSummary } from '@/types';
import { buildFraSheet, fmt } from '@/composables/useFra';

const props = defineProps<{ indicators: FraIndicatorRow[]; summary: FraSummary; year: number; editableIds: number[]; selectedId: number | null }>();
const emit = defineEmits<{ open: [indicator: FraIndicatorRow] }>();

/** The same rows as the Excel download; the first seven are the title block and the header. */
const rows = computed(() => buildFraSheet(props.indicators, props.summary, props.year));
const header = computed(() => rows.value[6]);
const body = computed(() => rows.value.slice(7));
const byCode = computed(() => new Map(props.indicators.map((ind) => [ind.code, ind])));
const editable = computed(() => new Set(props.editableIds));

/** Columns 23 to 29 of the sheet are the quarter's analysis, in this order. */
const ANALYSIS: Array<keyof FraAnalysisFields> = ['obstacle', 'solution', 'follow_up', 'pic', 'deadline', 'evidence_url', 'previous_follow_up_url'];
const FIRST_ANALYSIS = 23;
const analysisKey = (i: number) => ANALYSIS[i - FIRST_ANALYSIS];

const show = (cell: string | number | null | undefined) => (typeof cell === 'number' ? fmt(cell) : (cell ?? ''));
const isUrl = (cell: unknown) => typeof cell === 'string' && /^https?:\/\//.test(cell);
/** A row with only the first cells filled is a tujuan or sasaran heading. */
const isHeading = (row: Array<string | number | null>) => row.length <= 2;
const indicatorOf = (row: Array<string | number | null>) => (typeof row[0] === 'string' ? byCode.value.get(row[0]) : undefined);
const isSelected = (row: Array<string | number | null>) => props.selectedId !== null && indicatorOf(row)?.id === props.selectedId;
/** The X and Y rows under a percent indicator carry numbers only; their analysis cells stay empty in the Excel. */
const isComponent = (row: Array<string | number | null>) => row[0] === null && typeof row[1] === 'string' && /^[XY]:/.test(row[1]);

/** Whether an analysis cell shows the PJ's edited text or the system's. */
function origin(ind: FraIndicatorRow | undefined, i: number): 'edited' | 'system' | null {
    const key = analysisKey(i);
    const v = ind?.values[props.summary.quarter];
    if (!key || !v || !v[key]) return null;
    return v.edited_analysis?.[key] ? 'edited' : 'system';
}
</script>

<template>
    <div class="max-h-[75vh] overflow-auto rounded-md border bg-white">
        <table class="min-w-max border-separate border-spacing-0 text-xs">
            <thead>
                <tr>
                    <template v-for="(cell, i) in header" :key="i">
                        <th :class="['sticky top-0 z-20 border-b border-r px-2 py-2 text-left font-semibold', i >= FIRST_ANALYSIS && i < FIRST_ANALYSIS + ANALYSIS.length ? 'bg-blue-50 text-blue-900' : 'bg-gray-100 text-gray-700', i === 0 ? 'left-0 z-30 w-20' : '', i === 1 ? 'left-20 z-30 w-72' : '', i > 1 ? 'min-w-28' : '']">
                            {{ cell }}
                        </th>
                        <th v-if="i === 1" class="sticky left-[23rem] top-0 z-30 w-24 border-b border-r bg-gray-100 px-2 py-2 text-left font-semibold text-gray-700">Analisis</th>
                    </template>
                </tr>
            </thead>
            <tbody>
                <tr v-for="(row, r) in body" :key="r">
                    <!-- The cell spans the whole sheet, so sticking it does nothing; the text inside sticks to the left edge instead. -->
                    <td v-if="isHeading(row)" :colspan="header.length + 1" class="border-b bg-blue-50 p-0 font-semibold text-gray-800">
                        <div class="sticky left-0 w-fit max-w-[min(48rem,calc(100vw-4rem))] px-2 py-1.5">{{ row.filter(Boolean).join(' ') }}</div>
                    </td>
                    <template v-else>
                        <template v-for="(_, i) in header" :key="i">
                            <td :class="['border-b border-r px-2 py-1 align-top', typeof row[i] === 'number' ? 'text-right tabular-nums' : '', i === 0 ? 'sticky left-0 z-10 w-20' : '', i === 1 ? 'sticky left-20 z-10 w-72 whitespace-normal' : '', isSelected(row) ? 'bg-blue-50' : i <= 1 ? 'bg-white' : '', i >= FIRST_ANALYSIS && i <= FIRST_ANALYSIS + 2 ? 'min-w-64 whitespace-pre-line' : '', isComponent(row) && analysisKey(i) ? 'bg-[repeating-linear-gradient(135deg,#f8fafc_0_6px,#eef2f6_6px_7px)]' : '']">
                                <span v-if="i <= FIRST_ANALYSIS + 2 && origin(indicatorOf(row), i)"
                                      :class="['mb-0.5 inline-block rounded-full px-1.5 text-[10px] font-semibold', origin(indicatorOf(row), i) === 'edited' ? 'bg-blue-50 text-blue-700' : 'bg-gray-100 text-gray-500']">
                                    {{ origin(indicatorOf(row), i) === 'edited' ? 'Disunting' : 'Sistem' }}
                                </span>
                                <br v-if="i <= FIRST_ANALYSIS + 2 && origin(indicatorOf(row), i)" />
                                <a v-if="isUrl(row[i])" :href="String(row[i])" target="_blank" rel="noopener" class="text-blue-700 underline">Tautan</a>
                                <template v-else>{{ show(row[i]) }}</template>
                            </td>
                            <td v-if="i === 1" :class="['sticky left-[23rem] z-10 w-24 border-b border-r px-2 py-1 align-top', isSelected(row) ? 'bg-blue-50' : 'bg-white']">
                                <button v-if="indicatorOf(row)" type="button"
                                        :class="['inline-flex min-h-8 items-center gap-1 whitespace-nowrap rounded-md border px-2 text-xs font-semibold hover:bg-gray-50', editable.has(indicatorOf(row)!.id) ? 'text-primary' : 'text-gray-700']"
                                        :aria-label="`${editable.has(indicatorOf(row)!.id) ? 'Sunting' : 'Lihat'} analisis ${row[0]}`"
                                        @click="emit('open', indicatorOf(row)!)">
                                    <component :is="editable.has(indicatorOf(row)!.id) ? Pencil : Eye" class="h-3.5 w-3.5" aria-hidden="true" />
                                    {{ editable.has(indicatorOf(row)!.id) ? 'Sunting' : 'Lihat' }}
                                </button>
                            </td>
                        </template>
                    </template>
                </tr>
            </tbody>
        </table>
    </div>
</template>
