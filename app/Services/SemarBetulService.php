<?php

namespace App\Services;

use App\Services\Concerns\BuildsSemarBetulRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/**
 * Klien Bridging API Kunjungan Pasien Semar Betul.
 *
 * Endpoint hanya mendukung filter tahun + pagination (tanpa parameter search),
 * jadi seluruh halaman tahun tersebut ditarik sekali lalu di-cache. Pencarian
 * nama/NIK dilakukan di memori oleh pemanggil (lihat WilkerController).
 */
class SemarBetulService
{
    use BuildsSemarBetulRequest;

    private const CACHE_PREFIX = 'semar-betul:kunjungan:v6:';

    private const PER_PAGE = 100;

    /**
     * Daftar pasien unik dari kunjungan tahun tertentu.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function patients(int $tahun): Collection
    {
        $ttl = max(60, (int) config('services.semar_betul.cache_ttl', 600));
        $maxPages = max(1, (int) config('services.semar_betul.max_pages', 50));

        $meta = $this->cachedMeta($tahun);
        if ($meta === null) {
            return $this->loadYear($tahun, $ttl, $maxPages);
        }

        $totalPages = min(max(1, (int) ($meta['total_pages'] ?? 1)), $maxPages);
        $patients = [];

        for ($page = 1; $page <= $totalPages; $page++) {
            $rows = Cache::get($this->pageCacheKey($tahun, $page));

            // Cache sebagian hilang (mis. sebagian kunci ter-evict): tarik ulang.
            if (! is_array($rows)) {
                return $this->loadYear($tahun, $ttl, $maxPages);
            }

            $patients = $this->mergeRows($patients, $rows);
        }

        return collect($patients)->values();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findPatient(int $tahun, string $pasienCode): ?array
    {
        $patient = $this->patients($tahun)->first(
            fn ($pasien) => is_array($pasien)
                && ($pasien['semar_pasien_code'] ?? null) === $pasienCode,
        );

        return is_array($patient) ? $patient : null;
    }

    /**
     * Tarik seluruh halaman tahun dari API, simpan tiap halaman sebagai satu
     * kunci cache, dan kembalikan gabungan pasiennya.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function loadYear(int $tahun, int $ttl, int $maxPages): Collection
    {
        $this->forgetYear($tahun, $maxPages);

        $patients = [];
        $page = 1;
        $lastPage = 1;

        do {
            $payload = $this->fetchPage($tahun, $page);
            $meta = is_array($payload['meta'] ?? null) ? $payload['meta'] : [];
            $totalPages = max(1, (int) ($meta['total_pages'] ?? 1));

            $rows = [];
            foreach (($payload['data'] ?? []) as $row) {
                if (! is_array($row)) {
                    continue;
                }

                $normalized = $this->normalize($row);
                if ($normalized === null) {
                    continue;
                }

                $rows[] = $normalized;
            }

            // Satu halaman per kunci supaya tiap insert ke tabel cache kecil.
            $this->putCache($this->pageCacheKey($tahun, $page), $rows, $ttl);
            $patients = $this->mergeRows($patients, $rows);

            $hasNext = (bool) ($meta['has_next'] ?? ($page < $totalPages));
            $lastPage = $page;
            $page++;
        } while ($hasNext && $page <= $totalPages && $page <= $maxPages);

        $this->putCache($this->metaCacheKey($tahun), [
            'total_pages' => $lastPage,
            'fetched_at' => now()->toDateTimeString(),
        ], $ttl);

        return collect($patients)->values();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function cachedMeta(int $tahun): ?array
    {
        $meta = Cache::get($this->metaCacheKey($tahun));

        return is_array($meta) ? $meta : null;
    }

    private function forgetYear(int $tahun, int $maxPages): void
    {
        try {
            Cache::forget($this->metaCacheKey($tahun));

            for ($page = 1; $page <= $maxPages; $page++) {
                Cache::forget($this->pageCacheKey($tahun, $page));
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $patients
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, array<string, mixed>>
     */
    private function mergeRows(array $patients, array $rows): array
    {
        foreach ($rows as $normalized) {
            if (! is_array($normalized)) {
                continue;
            }

            $key = $normalized['semar_pasien_code']
                ?? $normalized['nik']
                ?? $normalized['name'];

            if (! isset($patients[$key])) {
                $patients[$key] = $normalized;

                continue;
            }

            $patients[$key]['visit_count']++;
            if (($normalized['tgl_kunjungan'] ?? '') > ($patients[$key]['tgl_kunjungan'] ?? '')) {
                $patients[$key]['tgl_kunjungan'] = $normalized['tgl_kunjungan'];
            }
        }

        return $patients;
    }

    private function metaCacheKey(int $tahun): string
    {
        return self::CACHE_PREFIX."meta:{$tahun}";
    }

    private function pageCacheKey(int $tahun, int $page): string
    {
        return self::CACHE_PREFIX."page:{$tahun}:{$page}";
    }

    /**
     * Tulis ke cache tanpa menggagalkan request kalau backend cache menolak
     * (mis. max_allowed_packet). Data tetap dikembalikan ke pemanggil; hanya
     * kecepatan cache yang hilang.
     */
    private function putCache(string $key, mixed $value, int $ttl): void
    {
        try {
            Cache::put($key, $value, now()->addSeconds($ttl));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchPage(int $tahun, int $page): array
    {
        $config = config('services.semar_betul');

        $response = $this->semarBetulRequest()
            ->post(rtrim((string) $config['base_url'], '/').'/kunjungan', [
                'tahun' => $tahun,
                'page' => $page,
                'per_page' => self::PER_PAGE,
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('Semar Betul menolak permintaan (HTTP '.$response->status().').');
        }

        $payload = $response->json();
        if (! is_array($payload) || ($payload['status'] ?? false) !== true) {
            throw new RuntimeException(
                is_array($payload) && filled($payload['info'] ?? null)
                    ? (string) $payload['info']
                    : 'Respons Semar Betul tidak valid.',
            );
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    private function normalize(array $row): ?array
    {
        $name = trim((string) ($row['name'] ?? ''));
        if ($name === '') {
            return null;
        }

        $code = trim((string) ($row['pasien'] ?? ''));
        // API Semar Betul menambahkan kutip di depan NIK (CONCAT(CHAR(39), nik))
        // agar terbaca sebagai teks. Bersihkan semua karakter selain digit dan
        // tanda masker supaya penggabungan dengan pasien lokal tetap cocok.
        $nik = preg_replace('/[^0-9*]/', '', trim((string) ($row['nik'] ?? ''))) ?? '';

        return [
            'semar_pasien_code' => $code !== '' ? $code : null,
            'tb_03' => trim((string) ($row['tb_03'] ?? '')) ?: null,
            'no_cm' => trim((string) ($row['no_cm'] ?? '')) ?: null,
            'name' => $name,
            'nik' => $nik,
            'nik_complete' => (bool) preg_match('/^\d{16}$/', $nik),
            'age' => $row['age'] ?? null,
            'gender' => $row['gender'] ?? null,
            'puskesmas' => $row['puskesmas'] ?? null,
            'faskes' => $row['faskes'] ?? null,
            'kecamatan' => $row['regency'] ?? null,
            'kelurahan' => $row['village'] ?? null,
            'address' => $row['address'] ?? null,
            'pekerjaan' => $row['pekerjaan'] ?? null,
            'nama_kepala_keluarga' => $row['nama_kepala_keluarga'] ?? null,
            'pekerjaan_kepala_keluarga' => $row['pekerjaan_kepala_keluarga'] ?? null,
            'pola_asuh' => $row['pola_asuh'] ?? null,
            'status_pernikahan_orang_tua' => $row['status_pernikahan_orang_tua'] ?? null,
            'status_hamil' => $row['status_hamil'] ?? null,
            'perilaku_merokok' => $row['perilaku_merokok'] ?? null,
            'anggota_keluarga_merokok' => $row['anggota_keluarga_merokok'] ?? null,
            'kepemilikan_jkn' => $row['kepemilikan_jkn'] ?? null,
            'mendapatkan_bantuan' => $row['mendapatkan_bantuan'] ?? null,
            'tgl_kunjungan' => $row['tgl_kunjungan'] ?? ($row['date_start'] ?? null),
            'visit_count' => 1,
        ];
    }
}
