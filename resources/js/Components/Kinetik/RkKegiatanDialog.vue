<script setup lang="ts">
import { computed } from 'vue';
import type { RkPanel } from '@/types';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/Components/ui/dialog';
import { achievementPercent, periodText, withUnit } from '@/composables/useAchievement';
import { useDateFormat } from '@/composables/useDateFormat';

/**
 * The members' kegiatan behind one RK in the period, opened from a line of the meeting table, read only. It is built
 * from the RK panels, which the server sends only to the PJ, the head and admins: a member never gets them.
 */
const props = defineProps<{ panel: RkPanel | null; periodLabel: string }>();
const emit = defineEmits<{ close: [] }>();

const { formatDate } = useDateFormat();
const when = (k: { date_start: string; date_end: string }) => periodText({ ...k, time_start: null, time_end: null }, d => formatDate(d, { day: 'numeric', month: 'short' }));
const count = computed(() => props.panel?.entries.reduce((n, e) => n + e.kegiatan.length, 0) ?? 0);
</script>

<template>
    <Dialog :open="panel !== null" @update:open="(v: boolean) => { if (!v) emit('close'); }">
        <DialogContent v-if="panel" class="max-h-[90vh] overflow-y-auto sm:max-w-3xl">
            <DialogHeader>
                <DialogTitle class="pr-8">Kegiatan anggota: {{ panel.rk_description }}</DialogTitle>
                <DialogDescription>{{ periodLabel }} · {{ count }} kegiatan dari {{ panel.entries.length }} anggota{{ panel.project_name ? ` · ${panel.project_name}` : '' }}. Hanya PJ, pimpinan, dan admin yang melihat rincian ini.</DialogDescription>
            </DialogHeader>

            <p v-if="!panel.entries.length" class="rounded-md border border-dashed bg-gray-50 py-8 text-center text-sm text-gray-600">Belum ada kegiatan anggota untuk RK ini pada periode ini.</p>
            <ul v-else class="space-y-3">
                <li v-for="e in panel.entries" :key="e.employee_id" class="rounded-lg border">
                    <h3 class="border-b bg-gray-50 px-3 py-2 text-sm font-semibold">{{ e.name }}</h3>
                    <ul class="divide-y">
                        <li v-for="k in e.kegiatan" :key="k.id" class="space-y-1 px-3 py-2 text-sm">
                            <p class="font-medium text-gray-900">{{ k.description }} <span class="font-normal text-gray-600">· {{ when(k) }}</span></p>
                            <p v-if="k.from_note" class="whitespace-pre-line text-gray-700">{{ k.lines.join(' ') }}</p>
                            <p class="text-xs tabular-nums text-gray-700">
                                Target {{ withUnit(k.target, k.unit) }} · Realisasi {{ withUnit(k.capaian, k.unit) }}<template v-if="achievementPercent(k.capaian, k.target) !== null"> · Capaian {{ achievementPercent(k.capaian, k.target) }}%</template>
                            </p>
                        </li>
                    </ul>
                </li>
            </ul>
        </DialogContent>
    </Dialog>
</template>
