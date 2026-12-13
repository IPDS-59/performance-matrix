<script setup lang="ts">
import AppLayout from '@/Layouts/AppLayout.vue';
import { Head, router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/Components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/ui/table';
import { AlertCircle, CheckCircle2, ChevronLeft, ChevronRight, Circle, Clock, ExternalLink } from 'lucide-vue-next';
import { useDateFormat } from '@/composables/useDateFormat';
import type { KipActivityRow, Paginated } from '@/types';

const props = defineProps<{
    activities: Paginated<KipActivityRow>;
    filters: {
        q: string;
        /** Admin: sent to the atasan. Pantau Kegiatan: where the kegiatan stands against kipApp. */
        status: 'all' | 'sent' | 'unsent' | 'in_kipapp' | 'kinetik_only' | 'failed';
        period: 'all' | 'week' | 'month' | 'quarter';
        /** Anchor date of the period (YYYY-MM-DD). */
        date: string;
        from: string | null;
        to: string | null;
    };
    stats: { total: number; sent?: number; in_kipapp?: number; kinetik_only?: number; failed?: number };
    canViewAll: boolean;
}>();

const search = ref(props.filters.q);
const status = ref(props.filters.status);
const period = ref(props.filters.period);
const anchor = ref(props.filters.date);

// Pantau Kegiatan: one filter per kipApp state, with its count.
const KIP_FILTERS = computed(() => [
    { value: 'all', label: 'Semua', count: props.stats.total },
    { value: 'in_kipapp', label: 'Di kipApp', count: props.stats.in_kipapp ?? 0 },
    { value: 'kinetik_only', label: 'Hanya di Kinetik', count: props.stats.kinetik_only ?? 0 },
    { value: 'failed', label: 'Gagal dikirim', count: props.stats.failed ?? 0 },
] as const);
const KIP_BADGE = {
    in_kipapp: { label: 'Di kipApp', icon: CheckCircle2, class: 'border-green-200 bg-green-100 text-green-800' },
    kinetik_only: { label: 'Hanya di Kinetik', icon: Clock, class: 'border-amber-200 bg-amber-50 text-amber-800' },
    failed: { label: 'Gagal dikirim', icon: AlertCircle, class: 'border-red-200 bg-red-50 text-red-800' },
} as const;

const PERIODS = [
    { value: 'all', label: 'Semua' },
    { value: 'week', label: 'Minggu' },
    { value: 'month', label: 'Bulan' },
    { value: 'quarter', label: 'Triwulan' },
] as const;
const MONTHS = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
const { formatWeekRange } = useDateFormat();

const periodLabel = computed(() => {
    const { from, to } = props.filters;
    if (!from || !to) return '';
    const d = new Date(`${from}T00:00:00`);
    if (props.filters.period === 'week') return formatWeekRange(from, to);
    if (props.filters.period === 'month') return `${MONTHS[d.getMonth()]} ${d.getFullYear()}`;
    return `Triwulan ${Math.floor(d.getMonth() / 3) + 1} ${d.getFullYear()}`;
});

// Move the anchor one week, month or quarter.
function shift(step: number) {
    const d = new Date(`${anchor.value}T00:00:00`);
    if (period.value === 'week') d.setDate(d.getDate() + 7 * step);
    else d.setMonth(d.getMonth() + (period.value === 'quarter' ? 3 : 1) * step, 1);
    anchor.value = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

let debounce: ReturnType<typeof setTimeout> | undefined;
watch([search, status, period, anchor], () => {
    clearTimeout(debounce);
    debounce = setTimeout(() => {
        router.get(
            route('kip-activities.index'),
            {
                q: search.value || undefined,
                status: status.value === 'all' ? undefined : status.value,
                period: period.value === 'all' ? undefined : period.value,
                date: period.value === 'all' ? undefined : anchor.value,
            },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    }, 300);
});

function formatDate(iso: string | null): string {
    if (!iso) return '—';
    return new Date(iso).toLocaleDateString('id-ID', { day: '2-digit', month: 'short', year: 'numeric' });
}
</script>

<template>
    <Head :title="canViewAll ? 'Kegiatan kipApp' : 'Pantau Kegiatan'" />
    <AppLayout>
        <template #title>{{ canViewAll ? 'Kegiatan kipApp' : 'Pantau Kegiatan' }}</template>

        <div class="mb-3 flex flex-wrap items-center gap-2">
            <div class="inline-flex rounded-md border bg-gray-50 p-0.5" role="tablist" aria-label="Periode">
                <button
                    v-for="p in PERIODS"
                    :key="p.value"
                    type="button"
                    role="tab"
                    :aria-selected="period === p.value"
                    :class="[
                        'rounded px-3 py-1.5 text-sm font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary',
                        period === p.value ? 'bg-white text-gray-900 shadow-sm' : 'text-gray-600 hover:text-gray-900',
                    ]"
                    @click="period = p.value"
                >
                    {{ p.label }}
                </button>
            </div>
            <div v-if="period !== 'all'" class="flex items-center rounded-md border bg-white">
                <button type="button" class="flex h-9 w-9 items-center justify-center text-gray-600 hover:bg-gray-50" aria-label="Periode sebelumnya" @click="shift(-1)">
                    <ChevronLeft class="h-4 w-4" />
                </button>
                <span class="min-w-[11rem] px-2 text-center text-sm font-semibold tabular-nums text-gray-800">{{ periodLabel }}</span>
                <button type="button" class="flex h-9 w-9 items-center justify-center text-gray-600 hover:bg-gray-50" aria-label="Periode berikutnya" @click="shift(1)">
                    <ChevronRight class="h-4 w-4" />
                </button>
            </div>
        </div>

        <div v-if="canViewAll" class="mb-4 flex flex-wrap items-center justify-between gap-3">
            <div class="text-sm text-gray-500">
                {{ $n(stats.sent ?? 0) }} dari {{ $n(stats.total) }} kegiatan sudah dikirim ke atasan<template v-if="periodLabel"> ({{ periodLabel }})</template>
            </div>
            <div class="flex items-center gap-2">
                <Select v-model="status">
                    <SelectTrigger class="w-44" aria-label="Filter status"><SelectValue /></SelectTrigger>
                    <SelectContent>
                        <SelectItem value="all">Semua status</SelectItem>
                        <SelectItem value="sent">Sudah dikirim</SelectItem>
                        <SelectItem value="unsent">Belum dikirim</SelectItem>
                    </SelectContent>
                </Select>
                <input
                    v-model="search"
                    type="search"
                    placeholder="Cari uraian / RK / pegawai…"
                    class="w-64 rounded-md border border-input bg-background px-3 py-2 text-sm shadow-sm focus:outline-none focus:ring-1 focus:ring-ring"
                />
            </div>
        </div>

        <div v-else class="mb-4 space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="inline-flex flex-wrap rounded-md border bg-white p-1" role="group" aria-label="Saring status kipApp">
                    <button
                        v-for="f in KIP_FILTERS"
                        :key="f.value"
                        type="button"
                        :aria-pressed="status === f.value"
                        :class="['flex items-center gap-1.5 rounded px-3 py-1.5 text-sm font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary', status === f.value ? 'bg-primary text-primary-foreground' : 'text-gray-700 hover:bg-gray-50']"
                        @click="status = f.value"
                    >
                        {{ f.label }} <span class="tabular-nums opacity-80">({{ $n(f.count) }})</span>
                    </button>
                </div>
                <input
                    v-model="search"
                    type="search"
                    placeholder="Cari kegiatan / RK…"
                    aria-label="Cari kegiatan"
                    class="w-64 rounded-md border border-input bg-background px-3 py-2 text-sm shadow-sm focus:outline-none focus:ring-1 focus:ring-ring"
                />
            </div>
            <p class="text-sm text-gray-600">
                <template v-if="stats.kinetik_only">{{ $n(stats.kinetik_only) }} kegiatan<template v-if="periodLabel"> ({{ periodLabel }})</template> belum ada di kipApp. Lengkapi dan kirim dari Rekap Mingguan.</template>
                <template v-else>Semua kegiatan<template v-if="periodLabel"> ({{ periodLabel }})</template> sudah ada di kipApp.</template>
                Kolom <b>Dikirim</b> adalah pengiriman ke atasan, langkah terpisah.
            </p>
        </div>

        <div class="rounded-md border bg-white">
            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead v-if="canViewAll">Pegawai</TableHead>
                        <TableHead>Tanggal</TableHead>
                        <TableHead>Uraian</TableHead>
                        <TableHead>Rencana Kinerja</TableHead>
                        <TableHead class="text-center">Progres</TableHead>
                        <TableHead v-if="canViewAll" class="text-center">Status</TableHead>
                        <TableHead v-else>kipApp</TableHead>
                        <TableHead class="text-center">Bukti</TableHead>
                        <TableHead v-if="!canViewAll">Dikirim</TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    <TableRow v-for="act in activities.data" :key="act.id">
                        <TableCell v-if="canViewAll">
                            <div class="font-medium">{{ act.employee_name }}</div>
                            <div v-if="act.nip_lama" class="font-mono text-xs text-gray-400">{{ act.nip_lama }}</div>
                        </TableCell>
                        <TableCell class="whitespace-nowrap text-sm">{{ formatDate(act.date_start) }}</TableCell>
                        <TableCell class="max-w-md">
                            <div class="line-clamp-2 text-sm">{{ act.description ?? '—' }}</div>
                        </TableCell>
                        <TableCell class="max-w-xs">
                            <div class="line-clamp-2 text-sm text-gray-600">{{ act.rk_name ?? '—' }}</div>
                        </TableCell>
                        <TableCell class="text-center text-sm">{{ act.progress != null ? act.progress + '%' : '—' }}</TableCell>
                        <TableCell v-if="!canViewAll && act.kip">
                            <span :class="['inline-flex items-center gap-1 whitespace-nowrap rounded-full border px-2 py-0.5 text-xs font-medium', KIP_BADGE[act.kip].class]">
                                <component :is="KIP_BADGE[act.kip].icon" class="h-3 w-3" aria-hidden="true" />
                                {{ KIP_BADGE[act.kip].label }}
                            </span>
                            <p v-if="act.push_error" class="mt-1 line-clamp-2 max-w-xs text-xs text-red-700" :title="act.push_error">{{ act.push_error }}</p>
                        </TableCell>
                        <TableCell v-if="canViewAll" class="text-center">
                            <span
                                :class="act.is_sent
                                    ? 'inline-flex items-center gap-1 rounded-full border border-green-200 bg-green-100 px-2 py-0.5 text-xs font-medium text-green-700'
                                    : 'inline-flex items-center gap-1 rounded-full border border-gray-200 bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-500'"
                            >
                                <component :is="act.is_sent ? CheckCircle2 : Circle" class="h-3 w-3" />
                                {{ act.is_sent ? 'Terkirim' : 'Belum' }}
                            </span>
                        </TableCell>
                        <TableCell class="text-center">
                            <a v-if="act.evidence_url" :href="act.evidence_url" target="_blank" rel="noopener" class="inline-flex text-blue-600 hover:text-blue-800">
                                <ExternalLink class="h-4 w-4" />
                            </a>
                            <span v-else class="text-gray-300">—</span>
                        </TableCell>
                        <TableCell v-if="!canViewAll" class="whitespace-nowrap text-sm text-gray-700">{{ act.sent_at ? formatDate(act.sent_at) : '–' }}</TableCell>
                    </TableRow>
                    <TableRow v-if="activities.data.length === 0">
                        <TableCell :colspan="7" class="py-10 text-center text-sm text-gray-500">
                            {{ canViewAll ? 'Belum ada kegiatan tersinkron.' : 'Tidak ada kegiatan untuk saringan ini.' }}
                        </TableCell>
                    </TableRow>
                </TableBody>
            </Table>
        </div>

        <!-- Pagination -->
        <div v-if="activities.last_page > 1" class="mt-4 flex items-center justify-center gap-1">
            <template v-for="link in activities.links" :key="link.label">
                <button
                    v-if="link.url"
                    type="button"
                    :class="['rounded px-3 py-1.5 text-xs transition-colors', link.active ? 'bg-primary text-white' : 'text-gray-600 hover:bg-gray-100']"
                    @click="router.get(link.url, {}, { preserveState: true, preserveScroll: true })"
                    v-html="link.label"
                />
                <span v-else class="px-2 py-1.5 text-xs text-gray-300" v-html="link.label" />
            </template>
        </div>
    </AppLayout>
</template>
