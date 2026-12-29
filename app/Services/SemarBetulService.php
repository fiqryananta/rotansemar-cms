<?php

namespace App\Services;

use App\Services\Concerns\BuildsSemarBetulRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Klien Bridging API Pasien Semar Betul (real-time per halaman).
 *
 * Semua pencarian, filter wilayah, pengurutan, dan pagination dilakukan di
 * API Semar Betul (/kunjungan/pasien), sehingga Rotan Semar tidak perlu
 * menarik seluruh data satu tahun.
 */
class SemarBetulService
{
    use BuildsSemarBetulRequest;

    private const MAX_PER_PAGE = 100;

    private const NIK_CHUNK_SIZE = 1000;

    /**
     * Satu halaman daftar pasien unik Semar Betul.
     *
     * @param  array<string, mixed>  $filters  search, name, faskes, puskesmas, kecamatan, kelurahan, pasien, nik
     * @return array{data: Collection<int, array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int, has_next: bool}
     */
    public function paginate(int $tahun, array $filters = [], int $page = 1, int $perPage = 10): array
    {
        $perPage = max(1, min(self::MAX_PER_PAGE, $perPage));
        $page = max(1, $page);

        $payload = $this->request(
            '/kunjungan/pasien',
            $this->buildBody($tahun, $filters, $page, $perPage),
        );

        $meta = is_array($payload['meta'] ?? null) ? $payload['meta'] : [];

        $rows = collect($payload['data'] ?? [])
            ->filter(fn ($row) => is_array($row))
            ->map(fn (array $row) => $this->normalize($row))
            ->filter()
            ->values();

        $total = (int) ($meta['total'] ?? $rows->count());
        $totalPages = (int) ($meta['total_pages'] ?? ($total > 0 ? (int) ceil($total / $perPage) : 0));

        return [
            'data' => $rows,
            'total' => $total,
            'page' => (int) ($meta['page'] ?? $page),
            'per_page' => (int) ($meta['per_page'] ?? $perPage),
            'total_pages' => $totalPages,
            'has_next' => (bool) ($meta['has_next'] ?? ($page < $totalPages)),
        ];
    }

    /**
     * Ambil pasien pada rentang indeks [start, end) dari daftar Semar Betul
     * (urut nama). Dipakai untuk menggabungkan pasien lokal pada halaman yang
     * sedang dibuka tanpa harus mengambil seluruh daftar.
     *
     * @param  array<string, mixed>  $filters
     * @return array{data: Collection<int, array<string, mixed>>, total: int}
     */
    public function range(int $tahun, array $filters, int $start, int $end): array
    {
        $start = max(0, $start);
        $end = max($start, $end);

        if ($end === $start) {
            return ['data' => collect(), 'total' => 0];
        }

        $perPage = max(1, min(self::MAX_PER_PAGE, $end - $start));
        $firstPage = intdiv($start, $perPage) + 1;
        $lastPage = intdiv($end - 1, $perPage) + 1;

        $bodies = [];
        for ($page = $firstPage; $page <= $lastPage; $page++) {
            $bodies[$page] = $this->buildBody($tahun, $filters, $page, $perPage);
        }

        $payloads = $this->postPool($bodies, '/kunjungan/pasien');
        ksort($payloads);

        $rows = [];
        $total = 0;

        foreach ($payloads as $page => $payload) {
            $meta = is_array($payload['meta'] ?? null) ? $payload['meta'] : [];

            if ($page === $firstPage) {
                $total = (int) ($meta['total'] ?? 0);
            }

            foreach (($payload['data'] ?? []) as $row) {
                if (! is_array($row)) {
                    continue;
                }

                $normalized = $this->normalize($row);
                if ($normalized !== null) {
                    $rows[] = $normalized;
                }
            }
        }

        $skip = $start - ($firstPage - 1) * $perPage;
        $slice = array_slice($rows, $skip, $end - $start);

        return ['data' => collect($slice)->values(), 'total' => $total];
    }

    /**
     * Cek NIK pasien lokal terhadap daftar pasien Semar Betul (filter sama
     * dengan daftar pasien). Hasil dipetakan per NIK.
     *
     * @param  array<int, string>  $niks
     * @param  array<string, mixed>  $filters
     * @return Collection<string, array<string, mixed>>
     */
    public function matchNiks(int $tahun, array $niks, array $filters = []): Collection
    {
        $clean = [];
        foreach ($niks as $nik) {
            $value = trim((string) $nik);
            if ($value === '') {
                continue;
            }
            $clean[$value] = $value;
        }

        if ($clean === []) {
            return collect();
        }

        $bodies = [];
        foreach (array_chunk(array_values($clean), self::NIK_CHUNK_SIZE) as $index => $chunk) {
            $body = $this->buildBody($tahun, $filters, 1, 1);
            unset($body['page'], $body['per_page']);
            $body['niks'] = $chunk;
            $bodies[$index] = $body;
        }

        $payloads = $this->postPool($bodies, '/kunjungan/pasien_match');

        $matched = [];
        foreach ($payloads as $payload) {
            foreach (($payload['data'] ?? []) as $row) {
                if (! is_array($row)) {
                    continue;
                }

                $nik = preg_replace('/[^0-9*]/', '', trim((string) ($row['nik'] ?? ''))) ?? '';
                if ($nik === '') {
                    continue;
                }

                $matched[$nik] = [
                    'semar_pasien_code' => trim((string) ($row['pasien'] ?? '')) ?: null,
                    'no_cm' => trim((string) ($row['no_cm'] ?? '')) ?: null,
                    'tb_03' => trim((string) ($row['tb_03'] ?? '')) ?: null,
                    'name' => trim((string) ($row['name'] ?? '')),
                    'nik' => $nik,
                ];
            }
        }

        return collect($matched);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findPatient(int $tahun, string $pasienCode): ?array
    {
        $code = trim($pasienCode);

        if ($code === '' || ! ctype_digit($code)) {
            return null;
        }

        $result = $this->paginate($tahun, ['pasien' => $code], 1, 1);

        return $result['data']->first();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function buildBody(int $tahun, array $filters, int $page, int $perPage): array
    {
        $body = [];

        foreach ($filters as $key => $value) {
            if ($value !== null && $value !== '') {
                $body[$key] = $value;
            }
        }

        $body['tahun'] = $tahun;
        $body['page'] = $page;
        $body['per_page'] = $perPage;

        return $body;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function request(string $path, array $data): array
    {
        $config = config('services.semar_betul');

        $response = $this->semarBetulRequest()
            ->asJson()
            ->post(rtrim((string) $config['base_url'], '/').$path, $data);

        return $this->validatePayload($response);
    }

    /**
     * @param  array<string, array<string, mixed>>  $bodiesByKey
     * @return array<string|int, array<string, mixed>>
     */
    private function postPool(array $bodiesByKey, string $path): array
    {
        $config = config('services.semar_betul');
        $url = rtrim((string) $config['base_url'], '/').$path;
        $concurrency = max(1, (int) ($config['concurrency'] ?? 6));

        $results = Http::pool(function (Pool $pool) use ($bodiesByKey, $url) {
            foreach ($bodiesByKey as $key => $body) {
                $this->configureSemarBetulRequest($pool->as((string) $key))
                    ->asJson()
                    ->post($url, $body);
            }
        }, $concurrency);

        $payloads = [];

        foreach ($bodiesByKey as $key => $body) {
            $result = $results[(string) $key] ?? null;

            if ($result instanceof Throwable) {
                throw new RuntimeException(
                    'Gagal menghubungi Semar Betul: '.$result->getMessage(),
                    0,
                    $result,
                );
            }

            if (! $result instanceof Response) {
                throw new RuntimeException('Respons Semar Betul tidak valid.');
            }

            $payloads[$key] = $this->validatePayload($result);
        }

        return $payloads;
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePayload(Response $response): array
    {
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
        // NIK dari Semar Betul bisa diawali kutip (dari query lama) atau
        // karakter non-digit; sisakan digit dan tanda masker saja.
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
            'visit_count' => (int) ($row['visit_count'] ?? 1),
        ];
    }
}
