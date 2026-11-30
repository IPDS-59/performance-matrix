<?php

use App\Kinetik\Auth\ConfigBearerAuthenticator;
use App\Kinetik\Data\KipActivityData;
use App\Kinetik\Data\KipPlanData;
use App\Kinetik\Exceptions\KipApiException;
use App\Kinetik\Sources\ApiKipActivitySource;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config([
        'kinetik.kip.base_url' => 'https://kipapp.bps.go.id/api',
        'kinetik.kip.token' => 'test-token-abc',
        'kinetik.kip.timeout' => 15,
    ]);
});

// ---------------------------------------------------------------------------
// fetchActivities — two-source SKP discovery
// ---------------------------------------------------------------------------

it('sends x-auth header on rkpegawai and belumkirim requests', function () {
    Http::fake([
        'kipapp.bps.go.id/api/v1/dashboard/rkpegawai*' => Http::response([
            ['jumlahrk' => 1, 'rk' => [
                ['skpid' => '1284341', 'periodeid' => 8, 'tahun' => 2026],
            ]],
        ], 200),
        'kipapp.bps.go.id/api/v1/dashboard/kegiatanpegawai/belumkirim*' => Http::response([], 200),
        'kipapp.bps.go.id/api/v1/kegiatan*' => Http::response([
            [
                'kegiatanperhariid' => '14168350',
                'rkid' => '13946149',
                'rencanakinerja' => 'Terlaksananya Kegiatan Press Release',
                'kegiatan' => 'Monitoring Penyiapan Dukungan TI',
                'tanggal' => '2026-06-02',
                'tanggalselesai' => null,
                'jammulai' => null,
                'jamselesai' => null,
                'progres' => 100,
                'capaian' => 'Press Release terlaksana',
                'datadukung' => 'https://www.youtube.com/watch?v=Cqhe-dMuoD8',
                'tanggalkirim' => null,
                'periodeid' => 8,
                'tahun' => 2026,
            ],
        ], 200),
    ]);

    $source = new ApiKipActivitySource(new ConfigBearerAuthenticator);
    $source->fetchActivities('340054274');

    Http::assertSent(function ($request) {
        return str_contains($request->url(), 'rkpegawai')
            && str_contains($request->url(), 'niplama=340054274')
            && $request->header('x-auth')[0] === 'Bearer test-token-abc';
    });

    Http::assertSent(function ($request) {
        return str_contains($request->url(), 'kegiatanpegawai/belumkirim')
            && str_contains($request->url(), 'niplama=340054274')
            && $request->header('x-auth')[0] === 'Bearer test-token-abc';
    });
});

it('resolves skpids from rkpegawai groups and calls kegiatan endpoint', function () {
    Http::fake([
        'kipapp.bps.go.id/api/v1/dashboard/rkpegawai*' => Http::response([
            ['jumlahrk' => 2, 'rk' => [
                ['skpid' => '111', 'periodeid' => 8],
                ['skpid' => '222', 'periodeid' => 8],
            ]],
        ], 200),
        'kipapp.bps.go.id/api/v1/dashboard/kegiatanpegawai/belumkirim*' => Http::response([], 200),
        'kipapp.bps.go.id/api/v1/kegiatan*' => Http::response([
            ['kegiatanperhariid' => '1', 'kegiatan' => 'A', 'tanggal' => '2026-06-01', 'tanggalkirim' => null],
        ], 200),
    ]);

    $source = new ApiKipActivitySource(new ConfigBearerAuthenticator);
    $source->fetchActivities('340054274');

    // 1 rkpegawai + 1 belumkirim + 2 kegiatan calls
    Http::assertSentCount(4);
    Http::assertSent(fn ($r) => str_contains($r->url(), 'skpid=111'));
    Http::assertSent(fn ($r) => str_contains($r->url(), 'skpid=222'));
});

it('also resolves skpids from belumkirim when rkpegawai yields none', function () {
    Http::fake([
        'kipapp.bps.go.id/api/v1/dashboard/rkpegawai*' => Http::response([], 200),
        'kipapp.bps.go.id/api/v1/dashboard/kegiatanpegawai/belumkirim*' => Http::response([
            ['jumlahkegiatan' => 2, 'kegiatan' => [
                ['skpid' => '333', 'jumlahkegiatan' => 1],
                ['skpid' => '444', 'jumlahkegiatan' => 1],
            ]],
        ], 200),
        'kipapp.bps.go.id/api/v1/kegiatan*' => Http::response([
            ['kegiatanperhariid' => '1', 'kegiatan' => 'A', 'tanggal' => '2026-06-01', 'tanggalkirim' => null],
        ], 200),
    ]);

    $source = new ApiKipActivitySource(new ConfigBearerAuthenticator);
    $source->fetchActivities('340054274');

    Http::assertSentCount(4); // rkpegawai + belumkirim + 2 kegiatan
    Http::assertSent(fn ($r) => str_contains($r->url(), 'skpid=333'));
    Http::assertSent(fn ($r) => str_contains($r->url(), 'skpid=444'));
});

it('de-duplicates skpids appearing in both rkpegawai and belumkirim', function () {
    Http::fake([
        'kipapp.bps.go.id/api/v1/dashboard/rkpegawai*' => Http::response([
            ['rk' => [['skpid' => '500']]],
        ], 200),
        'kipapp.bps.go.id/api/v1/dashboard/kegiatanpegawai/belumkirim*' => Http::response([
            ['jumlahkegiatan' => 1, 'kegiatan' => [
                ['skpid' => '500', 'jumlahkegiatan' => 1],
            ]],
        ], 200),
        'kipapp.bps.go.id/api/v1/kegiatan*' => Http::response([
            ['kegiatanperhariid' => '99', 'kegiatan' => 'X', 'tanggal' => '2026-06-01', 'tanggalkirim' => null],
        ], 200),
    ]);

    $source = new ApiKipActivitySource(new ConfigBearerAuthenticator);
    $source->fetchActivities('340054274');

    // rkpegawai + belumkirim + exactly 1 kegiatan call (not 2)
    Http::assertSentCount(3);
});

it('returns submitted activities (sentAt not null) — no longer filtered out', function () {
    Http::fake([
        'kipapp.bps.go.id/api/v1/dashboard/rkpegawai*' => Http::response([
            ['rk' => [['skpid' => '500']]],
        ], 200),
        'kipapp.bps.go.id/api/v1/dashboard/kegiatanpegawai/belumkirim*' => Http::response([], 200),
        'kipapp.bps.go.id/api/v1/kegiatan*' => Http::response([
            ['kegiatanperhariid' => '10', 'kegiatan' => 'Unsent', 'tanggal' => '2026-06-01', 'tanggalkirim' => null],
            ['kegiatanperhariid' => '11', 'kegiatan' => 'Sent', 'tanggal' => '2026-06-02', 'tanggalkirim' => '2026-06-03'],
        ], 200),
    ]);

    $source = new ApiKipActivitySource(new ConfigBearerAuthenticator);
    $activities = $source->fetchActivities('340054274');

    // Both rows returned — submitted one is NOT dropped
    expect($activities)->toHaveCount(2);
    $ids = $activities->pluck('externalId')->all();
    expect($ids)->toContain('10');
    expect($ids)->toContain('11');
    expect($activities->firstWhere('externalId', '11')->sentAt)->toBe('2026-06-03');
});

it('returns activities when rkpegawai yields skpid but belumkirim is empty (fully-submitted employee)', function () {
    Http::fake([
        'kipapp.bps.go.id/api/v1/dashboard/rkpegawai*' => Http::response([
            ['jumlahrk' => 1, 'rk' => [
                ['skpid' => '1285321', 'periodeid' => 8, 'tahun' => 2026],
            ]],
        ], 200),
        'kipapp.bps.go.id/api/v1/dashboard/kegiatanpegawai/belumkirim*' => Http::response([], 200),
        'kipapp.bps.go.id/api/v1/kegiatan*' => Http::response([
            ['kegiatanperhariid' => '20', 'kegiatan' => 'Already sent', 'tanggal' => '2026-06-05', 'tanggalkirim' => '2026-06-06'],
        ], 200),
    ]);

    $source = new ApiKipActivitySource(new ConfigBearerAuthenticator);
    $activities = $source->fetchActivities('340060924');

    expect($activities)->toHaveCount(1);
    expect($activities->first()->externalId)->toBe('20');
    expect($activities->first()->sentAt)->toBe('2026-06-06');
});

it('skips belumkirim entries where jumlahkegiatan is 0', function () {
    Http::fake([
        'kipapp.bps.go.id/api/v1/dashboard/rkpegawai*' => Http::response([], 200),
        'kipapp.bps.go.id/api/v1/dashboard/kegiatanpegawai/belumkirim*' => Http::response([
            ['jumlahkegiatan' => 0, 'kegiatan' => [
                ['skpid' => '999', 'jumlahkegiatan' => 0],
            ]],
        ], 200),
    ]);

    $source = new ApiKipActivitySource(new ConfigBearerAuthenticator);
    $activities = $source->fetchActivities('340054274');

    // rkpegawai + belumkirim, no kegiatan call
    Http::assertSentCount(2);
    expect($activities)->toHaveCount(0);
});

it('maps DTO fields from confirmed live response shape', function () {
    Http::fake([
        'kipapp.bps.go.id/api/v1/dashboard/rkpegawai*' => Http::response([
            ['rk' => [['skpid' => '1284341']]],
        ], 200),
        'kipapp.bps.go.id/api/v1/dashboard/kegiatanpegawai/belumkirim*' => Http::response([], 200),
        'kipapp.bps.go.id/api/v1/kegiatan*' => Http::response([
            [
                'kegiatanperhariid' => '14168350',
                'rkid' => '13946149',
                'rencanakinerja' => 'Terlaksananya Kegiatan Press Release yang Baik',
                'kegiatan' => 'Monitoring Penyiapan Dukungan TI untuk Press Release Juni 2026',
                'tanggal' => '2026-06-02',
                'tanggalselesai' => null,
                'jammulai' => null,
                'jamselesai' => null,
                'progres' => 100,
                'capaian' => 'Press Release terlaksana dengan lancar',
                'datadukung' => 'https://www.youtube.com/watch?v=Cqhe-dMuoD8',
                'tanggalkirim' => null,
                'periodeid' => 8,
                'tahun' => 2026,
            ],
        ], 200),
    ]);

    $source = new ApiKipActivitySource(new ConfigBearerAuthenticator);
    $activities = $source->fetchActivities('340054274');

    expect($activities)->toHaveCount(1);
    $dto = $activities->first();
    expect($dto)->toBeInstanceOf(KipActivityData::class);
    expect($dto->externalId)->toBe('14168350');
    expect($dto->rkExternalId)->toBe('13946149');
    expect($dto->rkName)->toBe('Terlaksananya Kegiatan Press Release yang Baik');
    expect($dto->description)->toBe('Monitoring Penyiapan Dukungan TI untuk Press Release Juni 2026');
    expect($dto->dateStart)->toBe('2026-06-02');
    expect($dto->progress)->toBe(100);
    expect($dto->achievementNote)->toBe('Press Release terlaksana dengan lancar');
    expect($dto->evidenceUrl)->toBe('https://www.youtube.com/watch?v=Cqhe-dMuoD8');
    expect($dto->sentAt)->toBeNull();
    expect($dto->periodId)->toBe('8');
    expect($dto->sourceYear)->toBe(2026);
});

it('returns empty collection when both rkpegawai and belumkirim return empty arrays', function () {
    Http::fake([
        'kipapp.bps.go.id/api/v1/dashboard/rkpegawai*' => Http::response([], 200),
        'kipapp.bps.go.id/api/v1/dashboard/kegiatanpegawai/belumkirim*' => Http::response([], 200),
    ]);

    $source = new ApiKipActivitySource(new ConfigBearerAuthenticator);
    $activities = $source->fetchActivities('340054274');

    expect($activities)->toHaveCount(0);
});

it('handles rkpegawai returning a single object {jumlahrk:0} instead of a list', function () {
    // kipApp returns an OBJECT (not a list) for employees with no RK.
    // Without normalisation, collect()->flatMap hands the closure an int -> TypeError.
    Http::fake([
        'kipapp.bps.go.id/api/v1/dashboard/rkpegawai*' => Http::response(['jumlahrk' => 0], 200),
        'kipapp.bps.go.id/api/v1/dashboard/kegiatanpegawai/belumkirim*' => Http::response([], 200),
    ]);

    $source = new ApiKipActivitySource(new ConfigBearerAuthenticator);
    $activities = $source->fetchActivities('340013832');

    expect($activities)->toHaveCount(0);
    Http::assertSentCount(2); // rkpegawai + belumkirim, no kegiatan call
});

it('throws KipApiException on 500 from rkpegawai', function () {
    Http::fake([
        'kipapp.bps.go.id/api/v1/dashboard/rkpegawai*' => Http::response(
            ['message' => 'Internal Server Error'],
            500
        ),
    ]);

    $source = new ApiKipActivitySource(new ConfigBearerAuthenticator);

    expect(fn () => $source->fetchActivities('340054274'))
        ->toThrow(KipApiException::class, 'kipApp API returned HTTP 500');
});

it('throws KipApiException on 500 from belumkirim', function () {
    Http::fake([
        'kipapp.bps.go.id/api/v1/dashboard/rkpegawai*' => Http::response([], 200),
        'kipapp.bps.go.id/api/v1/dashboard/kegiatanpegawai/belumkirim*' => Http::response(
            ['message' => 'Internal Server Error'],
            500
        ),
    ]);

    $source = new ApiKipActivitySource(new ConfigBearerAuthenticator);

    expect(fn () => $source->fetchActivities('340054274'))
        ->toThrow(KipApiException::class, 'kipApp API returned HTTP 500');
});

it('throws KipApiException on 500 from kegiatan endpoint', function () {
    Http::fake([
        'kipapp.bps.go.id/api/v1/dashboard/rkpegawai*' => Http::response([
            ['rk' => [['skpid' => '300']]],
        ], 200),
        'kipapp.bps.go.id/api/v1/dashboard/kegiatanpegawai/belumkirim*' => Http::response([], 200),
        'kipapp.bps.go.id/api/v1/kegiatan*' => Http::response(['message' => 'error'], 500),
    ]);

    $source = new ApiKipActivitySource(new ConfigBearerAuthenticator);

    expect(fn () => $source->fetchActivities('340054274'))
        ->toThrow(KipApiException::class, 'kipApp API returned HTTP 500');
});

// ---------------------------------------------------------------------------
// fetchActivitiesBySkp
// ---------------------------------------------------------------------------

it('fetchActivitiesBySkp returns all rows without filtering by tanggalkirim', function () {
    Http::fake([
        'kipapp.bps.go.id/api/v1/kegiatan*' => Http::response([
            ['kegiatanperhariid' => '10', 'kegiatan' => 'Unsent', 'tanggal' => '2026-06-01', 'tanggalkirim' => null],
            ['kegiatanperhariid' => '11', 'kegiatan' => 'Sent', 'tanggal' => '2026-06-02', 'tanggalkirim' => '2026-06-03'],
        ], 200),
    ]);

    $source = new ApiKipActivitySource(new ConfigBearerAuthenticator);
    $activities = $source->fetchActivitiesBySkp('999');

    expect($activities)->toHaveCount(2);
    Http::assertSent(fn ($r) => str_contains($r->url(), 'skpid=999'));
});

it('fetchActivitiesBySkp throws KipApiException on non-2xx', function () {
    Http::fake([
        'kipapp.bps.go.id/api/v1/kegiatan*' => Http::response([], 401),
    ]);

    $source = new ApiKipActivitySource(new ConfigBearerAuthenticator);

    expect(fn () => $source->fetchActivitiesBySkp('999'))
        ->toThrow(KipApiException::class, 'kipApp API returned HTTP 401');
});

// ---------------------------------------------------------------------------
// Plans (fetchPlans — shape still unconfirmed)
// ---------------------------------------------------------------------------

it('sends correct URL and header when fetching plans', function () {
    Http::fake([
        'kipapp.bps.go.id/api/v1/dashboard/rkpegawai*' => Http::response([
            ['id' => '201', 'uraian' => 'Rencana Kinerja A'],
        ], 200),
    ]);

    $source = new ApiKipActivitySource(new ConfigBearerAuthenticator);
    $plans = $source->fetchPlans('340054274');

    Http::assertSent(function ($request) {
        return str_contains($request->url(), 'rkpegawai')
            && str_contains($request->url(), 'niplama=340054274')
            && $request->header('x-auth')[0] === 'Bearer test-token-abc';
    });

    expect($plans)->toHaveCount(1);
    expect($plans->first())->toBeInstanceOf(KipPlanData::class);
    expect($plans->first()->externalId)->toBe('201');
});

it('throws KipApiException on a 401 response for plans', function () {
    Http::fake([
        'kipapp.bps.go.id/api/v1/dashboard/rkpegawai*' => Http::response(
            ['message' => 'Unauthorized'],
            401
        ),
    ]);

    $source = new ApiKipActivitySource(new ConfigBearerAuthenticator);

    expect(fn () => $source->fetchPlans('340054274'))
        ->toThrow(KipApiException::class, 'kipApp API returned HTTP 401');
});

it('does not add x-auth header when token is empty', function () {
    config(['kinetik.kip.token' => null]);

    Http::fake([
        'kipapp.bps.go.id/api/v1/dashboard/rkpegawai*' => Http::response([], 200),
        'kipapp.bps.go.id/api/v1/dashboard/kegiatanpegawai/belumkirim*' => Http::response([], 200),
    ]);

    $source = new ApiKipActivitySource(new ConfigBearerAuthenticator);
    $source->fetchActivities('340054274');

    Http::assertSent(function ($request) {
        return empty($request->header('x-auth'));
    });
});

// ---------------------------------------------------------------------------
// fetchActivities — third source: every monthly SKP of the period
// ---------------------------------------------------------------------------

it('fetches sent activities of past months through the period SKP list', function () {
    config(['kinetik.kip.periode_id' => 8]);

    // Live shape 2026-09-28: current month has no RK, nothing unsent, but two
    // past monthly SKPs still hold sent activities.
    Http::fake([
        'kipapp.bps.go.id/api/v1/dashboard/rkpegawai*' => Http::response(['jumlahrk' => 0], 200),
        'kipapp.bps.go.id/api/v1/dashboard/kegiatanpegawai/belumkirim*' => Http::response([], 200),
        'kipapp.bps.go.id/api/v1/skp*' => Http::response([
            ['id' => '1285321', 'pegawaiid' => '84890', 'statusskp' => 'Dinilai', 'periodepenilaianid' => 1],
            ['id' => '1286717', 'pegawaiid' => '84890', 'statusskp' => 'Dinilai', 'periodepenilaianid' => 2],
        ], 200),
        'kipapp.bps.go.id/api/v1/kegiatan?skpid=1285321' => Http::response([
            ['kegiatanperhariid' => '1', 'rkid' => '9', 'kegiatan' => 'Januari', 'tanggal' => '2026-01-05', 'periodeid' => 8, 'tahun' => 2026],
        ], 200),
        'kipapp.bps.go.id/api/v1/kegiatan?skpid=1286717' => Http::response([
            ['kegiatanperhariid' => '2', 'rkid' => '9', 'kegiatan' => 'Februari', 'tanggal' => '2026-02-03', 'periodeid' => 8, 'tahun' => 2026],
        ], 200),
    ]);

    $source = new ApiKipActivitySource(new ConfigBearerAuthenticator);
    $activities = $source->fetchActivities('340060924', '84890');

    expect($activities->pluck('externalId')->sort()->values()->all())->toBe(['1', '2']);
    Http::assertSent(fn ($request) => str_contains($request->url(), 'v1/skp?')
        && str_contains($request->url(), 'periodeid=8')
        && str_contains($request->url(), 'pegawaiid=84890')
        && str_contains($request->url(), 'jenis=2'));
});

it('skips the period SKP list when the kipApp employee id is unknown', function () {
    Http::fake([
        'kipapp.bps.go.id/api/v1/dashboard/rkpegawai*' => Http::response(['jumlahrk' => 0], 200),
        'kipapp.bps.go.id/api/v1/dashboard/kegiatanpegawai/belumkirim*' => Http::response([], 200),
    ]);

    $source = new ApiKipActivitySource(new ConfigBearerAuthenticator);

    expect($source->fetchActivities('340060924'))->toBeEmpty();
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'v1/skp?'));
});

// ---------------------------------------------------------------------------
// Completeness: whether every kegiatan of the period came back
// ---------------------------------------------------------------------------

function fakeFullPeriod(mixed $secondSkpKegiatan = []): void
{
    Http::fake([
        'kipapp.bps.go.id/api/v1/dashboard/rkpegawai*' => Http::response([], 200),
        'kipapp.bps.go.id/api/v1/dashboard/kegiatanpegawai/belumkirim*' => Http::response([], 200),
        'kipapp.bps.go.id/api/v1/skp*' => Http::response([['id' => 11], ['id' => 12]], 200),
        'kipapp.bps.go.id/api/v1/kegiatan?skpid=11' => Http::response([['kegiatanperhariid' => 1, 'kegiatan' => 'A', 'tanggal' => '2026-10-01']], 200),
        'kipapp.bps.go.id/api/v1/kegiatan?skpid=12' => Http::response($secondSkpKegiatan, 200),
    ]);
}

it('reports a complete fetch when every periodic SKP of the period answered with its kegiatan list', function () {
    fakeFullPeriod();
    $source = app(ApiKipActivitySource::class);

    expect($source->fetchActivities('340054274', '777'))->toHaveCount(1);
    expect($source->lastFetchWasComplete())->toBeTrue();
});

it('does not report a complete fetch without the kipApp pegawai id, since past SKP are then not read', function () {
    fakeFullPeriod();
    $source = app(ApiKipActivitySource::class);

    $source->fetchActivities('340054274');
    expect($source->lastFetchWasComplete())->toBeFalse();
});

it('does not report a complete fetch when one SKP answered with something other than a list', function () {
    fakeFullPeriod(['message' => 'sedang pemeliharaan']);
    $source = app(ApiKipActivitySource::class);

    $source->fetchActivities('340054274', '777');
    expect($source->lastFetchWasComplete())->toBeFalse();
});

// ---------------------------------------------------------------------------
// fetchMemberRks — the member's RK list, from the yearly and the periodic SKP
// ---------------------------------------------------------------------------

/** kipApp with one yearly SKP (11) and two periodic SKP (21, 22), as GET v1/skp and v1/skp/rk answer them. */
function fakeSkpRks(): void
{
    $rk = fn (string $id, string $text, int $jenis = 1) => ['rkid' => $id, 'rencanakinerja' => $text, 'rencanakinerjaatasan' => 'RK Ketua', 'timkerjaid' => '106453', 'jeniskinerja' => $jenis, 'tahun' => 2026];
    Http::fake(function ($request) use ($rk) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
        if (str_contains($request->url(), '/v1/skp/rk')) {
            return Http::response(match ($q['skpid'] ?? '') {
                '11' => [$rk('101', 'Terwujudnya Peningkatan Kompetensi Pengelola TIK')],
                // The yearly RK again (kipApp copies it into each quarter under a new rkid), and RK added only on the periodic SKP.
                '21' => [$rk('201', 'Terwujudnya Peningkatan Kompetensi Pengelola TIK'), $rk('202', 'Terlaksananya pengelolaan Post Enumeration Survei SE2026 yang berkualitas dan sesuai SOP')],
                '22' => [$rk('301', 'Terlaksananya  Pengelolaan Post Enumeration Survei SE2026 yang Berkualitas dan Sesuai SOP'), $rk('302', 'Terlaksananya Keikutsertaan dalam Rangka Kompilasi dan Update Konten Website PPID', 2)],
                default => [],
            });
        }

        return Http::response(($q['jenis'] ?? '') === '1' ? [['id' => 11]] : [['id' => 21], ['id' => 22]]);
    });
}

it('lists the RK of the periodic SKP too, since the yearly SKP is fixed at the start of the year', function () {
    fakeSkpRks();

    $names = (new ApiKipActivitySource(new ConfigBearerAuthenticator))->fetchMemberRks('9999')->map(fn ($rk) => $rk->name)->all();

    expect($names)->toBe([
        'Terwujudnya Peningkatan Kompetensi Pengelola TIK',
        'Terlaksananya pengelolaan Post Enumeration Survei SE2026 yang berkualitas dan sesuai SOP',
        'Terlaksananya Keikutsertaan dalam Rangka Kompilasi dan Update Konten Website PPID',
    ]);
});

it('keeps the yearly row of an RK that every quarter repeats, and an RK tambahan stays one', function () {
    fakeSkpRks();

    $rks = (new ApiKipActivitySource(new ConfigBearerAuthenticator))->fetchMemberRks('9999')->keyBy('name');

    expect($rks['Terwujudnya Peningkatan Kompetensi Pengelola TIK']->externalId)->toBe('101')
        ->and($rks['Terlaksananya Keikutsertaan dalam Rangka Kompilasi dan Update Konten Website PPID']->raw['jeniskinerja'])->toBe(2);
});
