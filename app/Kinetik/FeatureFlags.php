<?php

namespace App\Kinetik;

use App\Models\FeatureFlag;
use Illuminate\Support\Facades\Cache;

/**
 * The kipApp feature flags an admin can switch from the "Fitur" page. Each one is a `kinetik.kip.<key>` config
 * value read all over the app; a saved choice overrides the .env value when the app boots, so no caller changes.
 */
final class FeatureFlags
{
    private const CACHE_KEY = 'kinetik-feature-flags';

    /** @return array<string, array{label: string, description: string, tested: bool}> */
    public static function definitions(): array
    {
        return [
            'archive' => [
                'label' => 'Arsip kipApp',
                'description' => 'Menu "Arsip kipApp" untuk mengunduh riwayat kegiatan dan RK ke Excel. Mematikannya menyembunyikan menu dan menutup halamannya.',
                'tested' => true,
            ],
            'send_to_atasan' => [
                'label' => 'Kirim kegiatan ke atasan',
                'description' => 'Tombol untuk mengirim kegiatan yang sudah dikirim ke kipApp agar diperiksa atasan, dan menariknya kembali.',
                'tested' => true,
            ],
            'edit_after_push' => [
                'label' => 'Ubah dan hapus kegiatan setelah dikirim',
                'description' => 'Kegiatan yang sudah ada di kipApp boleh diubah atau dihapus selama belum dikirim ke atasan. Perubahan ikut ke kipApp.',
                'tested' => true,
            ],
            'push_only_finished' => [
                'label' => 'Kirim ke kipApp hanya bila lengkap',
                'description' => 'Kegiatan baru dikirim ke kipApp setelah progres 100, capaian, dan bukti dukung terisi. Mematikannya mengembalikan pengiriman otomatis pada tanggal mulai walau belum lengkap.',
                'tested' => true,
            ],
            'merge_repeated' => [
                'label' => 'Gabungkan kegiatan berulang saat dikirim',
                'description' => 'Kegiatan yang sudah lengkap, milik satu orang, satu RK, bertulisan sama dalam satu bulan, dikirim ke kipApp sebagai satu kegiatan dengan rentang tanggal diperpanjang, target dan capaian dijumlahkan. Yang digabung dibatalkan dan menunjuk ke yang dipertahankan. Belum diuji langsung ke kipApp.',
                'tested' => false,
            ],
            'atasan_rating' => [
                'label' => 'Nilai SKP oleh atasan di Kinetik',
                'description' => 'Halaman Nilai SKP: nilai dan umpan balik tiap RK dan perilaku, lalu Selesai menilai. Mematikannya mengembalikan tombol Nilai ke kipApp.',
                'tested' => false,
            ],
            'iki_write' => [
                'label' => 'Tambah dan hapus IKI di SKP Saya',
                'description' => 'Anggota menambah IKI pada RK di SKP yang masih Sedang dibuat, supaya SKP bisa dikirim tanpa membuka kipApp. Mematikannya menyembunyikan tombol IKI.',
                'tested' => true,
            ],
            'rk_tambahan_write' => [
                'label' => 'Kirim RK tambahan ke kipApp',
                'description' => 'Anggota menambah RK tambahan di Kinetik dan kegiatan di bawahnya, lalu RK itu dibuat di kipApp saat kegiatan pertama dikirim (panggilan yang sama dengan "Tambah Rencana Kinerja" di kipApp). Mematikannya: RK tambahan dibuat di kipApp, lalu masuk ke Kinetik lewat sinkronisasi.',
                'tested' => true,
            ],
            'structure_write' => [
                'label' => 'Buat RK Ketua, proyek dan RK Anggota di kipApp',
                'description' => 'Proyek dan RK yang dibuat di Kinetik ikut dibuat di kipApp dengan akun PJ. Mematikannya membuat proyek dan RK hanya tersimpan di Kinetik.',
                'tested' => false,
            ],
        ];
    }

    /** Put the saved choices over the config values. Safe before the table exists. */
    public static function apply(): void
    {
        $saved = rescue(fn () => Cache::rememberForever(self::CACHE_KEY, fn () => FeatureFlag::pluck('enabled', 'key')->all()), [], false);

        foreach (self::definitions() as $key => $_) {
            if (array_key_exists($key, $saved)) {
                config(["kinetik.kip.{$key}" => (bool) $saved[$key]]);
            }
        }
    }

    public static function set(string $key, bool $enabled, ?int $userId): void
    {
        abort_unless(array_key_exists($key, self::definitions()), 404);

        FeatureFlag::updateOrCreate(['key' => $key], ['enabled' => $enabled, 'changed_by' => $userId]);
        Cache::forget(self::CACHE_KEY);
        config(["kinetik.kip.{$key}" => $enabled]);
    }

    /** Drop the admin choice so the .env value stands again. */
    public static function reset(string $key): void
    {
        abort_unless(array_key_exists($key, self::definitions()), 404);

        FeatureFlag::where('key', $key)->delete();
        Cache::forget(self::CACHE_KEY);
    }
}
