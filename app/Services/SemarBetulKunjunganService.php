<?php

namespace App\Services;

use App\Services\Concerns\BuildsSemarBetulRequest;
use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * Klien Bridging API Kunjungan Semar Betul (list, detail, simpan, ubah, hapus).
 *
 * Endpoint Semar Betul: /tb/api/kunjungan_bridge/*. Basic auth dan base URL
 * memakai konfigurasi services.semar_betul yang sama dengan bridging lain.
 */
class SemarBetulKunjunganService
{
    use BuildsSemarBetulRequest;

    public const JENIS = ['kasus', 'rumah', 'mangkir', 'putus_obat'];

    /**
     * @param  array<string, mixed>  $filters
     * @return array{data: array<int, array<string, mixed>>, meta: array<string, mixed>}
     */
    public function daftar(string $jenis, array $filters): array
    {
        $payload = $this->request('/kunjungan_bridge/daftar', array_merge(
            ['jenis' => $jenis],
            $filters,
        ));

        return [
            'data' => is_array($payload['data'] ?? null) ? $payload['data'] : [],
            'meta' => is_array($payload['meta'] ?? null) ? $payload['meta'] : [],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{data: array<int, array<string, mixed>>, meta: array<string, mixed>}
     */
    public function pasienKandidat(array $filters): array
    {
        $payload = $this->request('/kunjungan_bridge/pasien_kandidat', $filters);

        return [
            'data' => is_array($payload['data'] ?? null) ? $payload['data'] : [],
            'meta' => is_array($payload['meta'] ?? null) ? $payload['meta'] : [],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function detail(string $jenis, int $id): ?array
    {
        $payload = $this->request('/kunjungan_bridge/detail', [
            'jenis' => $jenis,
            'id' => $id,
        ]);

        return is_array($payload['data'] ?? null) ? $payload['data'] : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function opsi(string $jenis): array
    {
        $payload = $this->request('/kunjungan_bridge/opsi', ['jenis' => $jenis]);

        return is_array($payload['data'] ?? null) ? $payload['data'] : [];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function simpan(array $data): array
    {
        $payload = $this->request('/kunjungan_bridge/simpan', $data);

        return is_array($payload['data'] ?? null) ? $payload['data'] : [];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function ubah(array $data): array
    {
        $payload = $this->request('/kunjungan_bridge/ubah', $data);

        return is_array($payload['data'] ?? null) ? $payload['data'] : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function hapus(string $jenis, int $id): array
    {
        $payload = $this->request('/kunjungan_bridge/hapus', [
            'jenis' => $jenis,
            'id' => $id,
        ]);

        return is_array($payload['data'] ?? null) ? $payload['data'] : [];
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

        if (! $response->successful()) {
            throw new RuntimeException(
                $this->errorMessage($response),
                $response->status(),
            );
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

    private function errorMessage(Response $response): string
    {
        $payload = $response->json();

        if (! is_array($payload) || ! filled($payload['info'] ?? null)) {
            return 'Semar Betul menolak permintaan (HTTP '.$response->status().').';
        }

        return (string) $payload['info'];
    }
}
