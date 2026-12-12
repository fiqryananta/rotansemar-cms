<?php

namespace App\Services;

use App\Services\Concerns\BuildsSemarBetulRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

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

    /**
     * Daftar pasien unik dari kunjungan tahun tertentu.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function patients(int $tahun): Collection
    {
        $ttl = max(60, (int) config('services.semar_betul.cache_ttl', 600));

        // Simpan sebagai array agar aman untuk semua cache driver. Nilai lama
        // (atau cache dari versi sebelumnya) bisa berupa array/Collection,
        // jadi hasil cache selalu dinormalisasi menjadi Collection.
        $cached = Cache::remember(
            "semar-betul:kunjungan:v5:{$tahun}",
            now()->addSeconds($ttl),
            fn () => $this->fetchPatients($tahun)->all(),
        );

        if ($cached instanceof Collection) {
            return $cached->values();
        }

        return collect(is_array($cached) ? $cached : [])->values();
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
     * @return Collection<int, array<string, mixed>>
     */
    private function fetchPatients(int $tahun): Collection
    {
        $maxPages = max(1, (int) config('services.semar_betul.max_pages', 50));
        $patients = [];
        $page = 1;

        do {
            $payload = $this->fetchPage($tahun, $page);
            $meta = is_array($payload['meta'] ?? null) ? $payload['meta'] : [];
            $totalPages = max(1, (int) ($meta['total_pages'] ?? 1));

            foreach (($payload['data'] ?? []) as $row) {
                if (! is_array($row)) {
                    continue;
                }

                $normalized = $this->normalize($row);
                if ($normalized === null) {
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

            $hasNext = (bool) ($meta['has_next'] ?? ($page < $totalPages));
            $page++;
        } while ($hasNext && $page <= $totalPages && $page <= $maxPages);

        return collect($patients)->values();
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
                'per_page' => 100,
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
