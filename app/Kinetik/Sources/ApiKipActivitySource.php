<?php

namespace App\Kinetik\Sources;

use App\Kinetik\Contracts\KipActivitySource;
use App\Kinetik\Contracts\KipAuthenticator;
use App\Kinetik\Contracts\ReportsCompleteness;
use App\Kinetik\Data\KipActivityData;
use App\Kinetik\Data\KipPlanData;
use App\Kinetik\Data\KipRkData;
use App\Kinetik\Exceptions\KipApiException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;

class ApiKipActivitySource implements KipActivitySource, ReportsCompleteness
{
    /** Whether the last fetchActivities() returned every kegiatan of the period (see ReportsCompleteness). */
    private bool $complete = false;

    public function __construct(
        private readonly KipAuthenticator $authenticator,
    ) {}

    /**
     * Fetch all daily activities (submitted + unsent) for the given NIP.
     *
     * SKP IDs are discovered from the UNION of two sources so that employees
     * who have already submitted everything are still covered:
     *
     *  1. GET /v1/dashboard/rkpegawai?niplama=<niplama>  (state-independent)
     *     Returns [{rk:[{skpid:...}]}]; extracts group['rk'][]['skpid'].
     *
     *  2. GET /v1/dashboard/kegiatanpegawai/belumkirim?niplama=<niplama>
     *     Returns groups of unsubmitted activity buckets; extracts skpid from
     *     group['kegiatan'][] where jumlahkegiatan > 0.
     *     Kept so freshly-created activities not yet in rkpegawai are covered.
     *
     * The two sets are union-ed and de-duplicated. For each skpid,
     * GET /v1/kegiatan?skpid=<skpid> is called and ALL rows (sent + unsent)
     * are returned — no filtering on sentAt.
     */
    public function fetchActivities(string $nipLama, ?string $pegawaiId = null): Collection
    {
        $this->complete = false;

        // Source 1: rkpegawai (state-independent)
        $rkResponse = $this->client()
            ->get('v1/dashboard/rkpegawai', ['niplama' => $nipLama]);

        if (! $rkResponse->successful()) {
            throw KipApiException::fromResponse($rkResponse, 'fetchActivities');
        }

        $rkSkpIds = collect($this->asGroups($rkResponse->json()))
            ->flatMap(function (array $group): array {
                $rk = $group['rk'] ?? [];

                return collect($rk)
                    ->pluck('skpid')
                    ->filter()
                    ->values()
                    ->all();
            });

        // Source 2: belumkirim (catches freshly-created activities not yet in rkpegawai)
        $belumKirimResponse = $this->client()
            ->get('v1/dashboard/kegiatanpegawai/belumkirim', ['niplama' => $nipLama]);

        if (! $belumKirimResponse->successful()) {
            throw KipApiException::fromResponse($belumKirimResponse, 'fetchActivities');
        }

        $belumKirimSkpIds = collect($this->asGroups($belumKirimResponse->json()))
            ->flatMap(function (array $group): array {
                $kegiatan = $group['kegiatan'] ?? [];

                return collect($kegiatan)
                    ->filter(fn (array $k): bool => ($k['jumlahkegiatan'] ?? 0) > 0)
                    ->pluck('skpid')
                    ->filter()
                    ->values()
                    ->all();
            });

        // Source 3: every periodic (quarterly) SKP of the period (what kipApp's own
        // "Pelaksanaan" page lists). rkpegawai only covers the current month and
        // belumkirim only unsent activities, so without this, activities already
        // sent in past months are never fetched.
        $periodSkpIds = $pegawaiId !== null ? $this->fetchPeriodSkpIds($pegawaiId) : collect();
        // Every periodic SKP of the period is read only with the pegawai id; an SKP that answers oddly clears this again.
        $this->complete = $pegawaiId !== null;

        $skpIds = $rkSkpIds
            ->merge($belumKirimSkpIds)
            ->merge($periodSkpIds)
            ->filter()
            ->unique()
            ->values();

        return $skpIds
            ->flatMap(fn (string $skpId): Collection => $this->fetchActivitiesBySkp($skpId))
            ->values();
    }

    /**
     * The member's RK: the yearly SKP first, then the periodic (quarterly) SKP. The yearly SKP is fixed at the start of the year, so
     * an RK added later only lives on a periodic SKP (asked on 2026-11-30 for an RK of projek PES SE2026). kipApp copies each RK into
     * every quarter under a new rkid, so an RK is kept once by its text, and the yearly row wins.
     *
     * A failed call throws, so the caller keeps the list it had rather than dropping the RK it could not read.
     */
    public function fetchMemberRks(string $pegawaiId): Collection
    {
        $response = $this->client()->get('v1/skp', [
            'periodeid' => config('kinetik.kip.periode_id'),
            'pegawaiid' => $pegawaiId,
            'jenis' => 1,
        ]);

        if (! $response->successful()) {
            throw KipApiException::fromResponse($response, 'fetchMemberRks');
        }

        $skps = $response->json();
        $yearlyIds = collect(is_array($skps) && array_is_list($skps) ? $skps : [])->pluck('id')->filter()->map(fn ($id) => (string) $id);

        return $yearlyIds->merge($this->fetchPeriodSkpIds($pegawaiId))
            ->unique()
            ->flatMap(function (string $skpId) {
                $response = $this->client()->get('v1/skp/rk', ['skpid' => $skpId]);
                if (! $response->successful()) {
                    throw KipApiException::fromResponse($response, 'fetchMemberRks');
                }
                $rows = $response->json();

                return is_array($rows) && array_is_list($rows) ? $rows : [];
            })
            ->filter(fn ($row) => is_array($row) && filled($row['rkid'] ?? null))
            ->map(fn (array $row) => KipRkData::fromApiRow($row))
            ->unique(fn (KipRkData $rk) => mb_strtolower(preg_replace('/\s+/', ' ', trim($rk->name))))
            ->values();
    }

    /**
     * SKP ids of every periodic (quarterly) SKP (jenis=2) an employee has in the configured
     * period, from GET v1/skp?periodeid=&pegawaiid=&jenis=2.
     *
     * @return Collection<int, string>
     */
    private function fetchPeriodSkpIds(string $pegawaiId): Collection
    {
        $response = $this->client()->get('v1/skp', [
            'periodeid' => config('kinetik.kip.periode_id'),
            'pegawaiid' => $pegawaiId,
            'jenis' => 2,
        ]);

        if (! $response->successful()) {
            throw KipApiException::fromResponse($response, 'fetchPeriodSkpIds');
        }

        $rows = $response->json();

        return collect(is_array($rows) && array_is_list($rows) ? $rows : [])
            ->pluck('id')
            ->filter()
            ->map(fn ($id) => (string) $id)
            ->values();
    }

    /**
     * Normalise a kipApp "groups" response into a list of group arrays.
     *
     * Some dashboard endpoints return a LIST of group objects when there is data
     * (`[{rk:[...]}]`) but a single associative object when empty
     * (`{jumlahrk:0}`). Wrap the object case so callers can always iterate
     * arrays; non-array / scalar payloads collapse to an empty list.
     *
     * @return array<int, array<string, mixed>>
     */
    private function asGroups(mixed $json): array
    {
        if (! is_array($json)) {
            return [];
        }

        $groups = array_is_list($json) ? $json : [$json];

        return array_values(array_filter($groups, 'is_array'));
    }

    /**
     * Fetch all per-day activity rows for a single SKP ID and map them to DTOs.
     * Does NOT filter by tanggalkirim — callers decide what to keep.
     */
    public function fetchActivitiesBySkp(string $skpId): Collection
    {
        $response = $this->client()
            ->get('v1/kegiatan', ['skpid' => $skpId]);

        if (! $response->successful()) {
            throw KipApiException::fromResponse($response, "fetchActivitiesBySkp SKP {$skpId}");
        }

        $rows = $response->json();

        if (! is_array($rows) || ! array_is_list($rows)) {
            // Not a kegiatan list (a message, a maintenance page): the kegiatan of this SKP are unknown, not gone.
            $this->complete = false;

            return collect();
        }

        return collect($rows)->filter(fn ($row) => is_array($row))->map(fn (array $row) => KipActivityData::fromApiRow($row))->values();
    }

    public function lastFetchWasComplete(): bool
    {
        return $this->complete;
    }

    /**
     * Fetch RK (rencana kinerja) plans for the given NIP.
     *
     * NOTE: The populated shape of this endpoint is still unconfirmed — it returned
     * `{jumlahrk:0}` during the 2026-06-04 live capture. KipPlanData uses defensive
     * candidate-key mapping until the shape is confirmed.
     */
    public function fetchPlans(string $nipLama): Collection
    {
        $response = $this->client()
            ->get('v1/dashboard/rkpegawai', ['niplama' => $nipLama]);

        if (! $response->successful()) {
            throw KipApiException::fromResponse($response, 'fetchPlans');
        }

        $rows = $response->json();

        if (! is_array($rows)) {
            return collect();
        }

        return collect($rows)->map(fn (array $row) => KipPlanData::fromApiRow($row));
    }

    private function client(): PendingRequest
    {
        $request = Http::baseUrl(config('kinetik.kip.base_url'))
            ->timeout(config('kinetik.kip.timeout'))
            ->acceptJson();

        return $this->authenticator->apply($request);
    }
}
