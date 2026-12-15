<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { Lock } from 'lucide-vue-next';
import type { FraAnalysisFields, FraIndicatorRow } from '@/types';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Textarea } from '@/Components/ui/textarea';

/**
 * The analysis of one indicator for one quarter, shown in the side panel of the sheet. The system version is compiled from the months
 * and cannot be changed here. The edited version starts as a copy of it: the PJ trims and rewrites it, and only this one goes to the Excel
 * when it has text. A field left empty falls back to the system's.
 */
const props = defineProps<{ indicator: FraIndicatorRow; quarter: number; editable: boolean; ownerTeam: string | null }>();
const emit = defineEmits<{ done: [] }>();

const FIELDS: Array<{ key: keyof FraAnalysisFields; label: string; long: boolean }> = [
    { key: 'obstacle', label: 'Kendala yang dihadapi', long: true },
    { key: 'solution', label: 'Solusi yang sudah dilakukan', long: true },
    { key: 'follow_up', label: 'Rencana tindak lanjut', long: true },
    { key: 'pic', label: 'PIC tindak lanjut', long: false },
    { key: 'deadline', label: 'Batas waktu tindak lanjut', long: false },
    { key: 'evidence_url', label: 'Link bukti dukung kinerja', long: false },
    { key: 'previous_follow_up_url', label: 'Link bukti dukung tindak lanjut triwulan sebelumnya', long: false },
];

const value = computed(() => props.indicator.values[props.quarter]);
const system = computed<FraAnalysisFields>(() => value.value?.system_analysis ?? ({} as FraAnalysisFields));
const edited = computed<FraAnalysisFields>(() => value.value?.edited_analysis ?? ({} as FraAnalysisFields));
const hasEdit = computed(() => FIELDS.some((f) => !!edited.value[f.key]));

// The form starts from the edited text, or the system's where nothing was edited.
const form = useForm(Object.fromEntries(FIELDS.map((f) => [f.key, edited.value[f.key] ?? system.value[f.key] ?? ''])) as Record<keyof FraAnalysisFields, string>);

const changed = computed(() => FIELDS.some((f) => (form[f.key] ?? '') !== (edited.value[f.key] ?? system.value[f.key] ?? '')));

function save() {
    // A field equal to the system's is stored as empty, so it keeps following the months.
    form.transform((data: Record<keyof FraAnalysisFields, string>) => Object.fromEntries(FIELDS.map((f) => [f.key, data[f.key] && data[f.key] !== (system.value[f.key] ?? '') ? data[f.key] : null])))
        .patch(route('fra.quarter-analysis', [props.indicator.id, props.quarter]), { preserveScroll: true, onSuccess: () => emit('done') });
}

function reset() {
    router.delete(route('fra.quarter-analysis.reset', [props.indicator.id, props.quarter]), { preserveScroll: true, onSuccess: () => emit('done') });
}
</script>

<template>
    <form v-if="editable" class="flex min-h-0 flex-1 flex-col" @submit.prevent="save">
        <div class="flex-1 space-y-4 overflow-y-auto px-4 py-3">
            <div v-for="f in FIELDS" :key="f.key">
                <div class="mb-1 flex items-center justify-between gap-2">
                    <Label :for="`fq-${indicator.id}-${f.key}`" class="text-xs font-semibold text-gray-700">{{ f.label }}</Label>
                    <span v-if="edited[f.key]" class="rounded-full bg-blue-50 px-2 py-0.5 text-[11px] font-medium text-blue-700">Disunting</span>
                </div>
                <Textarea v-if="f.long" :id="`fq-${indicator.id}-${f.key}`" v-model="form[f.key]" :rows="f.key === 'obstacle' ? 4 : 3" class="text-sm" />
                <Input v-else :id="`fq-${indicator.id}-${f.key}`" v-model="form[f.key]" />
                <details v-if="system[f.key] && f.long" :open="!!edited[f.key]" class="mt-1.5 rounded-md bg-gray-50 px-2 py-1.5 text-xs text-gray-600">
                    <summary class="cursor-pointer font-medium text-gray-700">Versi sistem (dari tiga bulan)</summary>
                    <p class="mt-1 whitespace-pre-line">{{ system[f.key] }}</p>
                </details>
            </div>
        </div>
        <div class="flex flex-wrap items-center justify-between gap-2 border-t px-4 py-3">
            <Button v-if="hasEdit" type="button" variant="outline" size="sm" @click="reset">Kembalikan ke versi sistem</Button>
            <span v-else />
            <Button type="submit" size="sm" :disabled="!changed || form.processing">{{ form.processing ? 'Menyimpan…' : 'Simpan versi sunting' }}</Button>
        </div>
    </form>

    <div v-else class="flex-1 space-y-3 overflow-y-auto px-4 py-3">
        <p class="flex items-center gap-1.5 rounded-md bg-gray-50 px-3 py-2 text-xs text-gray-600">
            <Lock class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
            {{ ownerTeam ? `Hanya PJ ${ownerTeam} yang bisa menyunting analisis ini.` : 'Tim pemilik indikator ini belum ditentukan.' }}
        </p>
        <dl class="space-y-3 text-sm">
            <div v-for="f in FIELDS" :key="f.key">
                <dt class="text-xs font-semibold text-gray-700">{{ f.label }}</dt>
                <dd class="mt-0.5 whitespace-pre-line break-words rounded-md border bg-gray-50 px-2 py-1.5 text-gray-800">{{ edited[f.key] || system[f.key] || '-' }}</dd>
            </div>
        </dl>
    </div>
</template>
