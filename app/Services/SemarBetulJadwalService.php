<?php

namespace App\Services;

use App\Services\Concerns\BuildsSemarBetulRequest;
use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * Klien Bridging API Jadwal Pengambilan Obat Semar Betul.
 *
 * Endpoint Semar Betul: /tb/api/kunjungan_bridge/jadwal_*.
 * Basic auth memakai konfigurasi services.semar_betul yang sama.
 */
class SemarBetulJadwalService
{
    use BuildsSemarBetulRequest;

    /**
     * @param  array<string, mixed>  $filters
     * @return array{data: array<int, array<string, mixed>>, meta: array<string, mixed>}
     */
    public function daftar(array $filters): array
    {
        $payload = $this->request('/kunjungan_bridge/jadwal_daftar', $filters);

        return [
            'data' => is_array($payload['data'] ?? null) ? $payload['data'] : [],
            'meta' => is_array($payload['meta'] ?? null) ? $payload['meta'] : [],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function detail(int $id): ?array
    {
        $payload = $this->request('/kunjungan_bridge/jadwal_detail', [
            'id_jadwal' => $id,
        ]);

        return is_array($payload['data'] ?? null) ? $payload['data'] : null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function faskes(): array
    {
        $payload = $this->request('/kunjungan_bridge/faskes_daftar', []);

        return is_array($payload['data'] ?? null) ? $payload['data'] : [];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function tambah(array $data): array
    {
        $payload = $this->request('/kunjungan_bridge/jadwal_tambah', $data);

        return is_array($payload['data'] ?? null) ? $payload['data'] : [];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function realisasi(array $data): array
    {
        $payload = $this->request('/kunjungan_bridge/jadwal_realisasi', $data);

        return is_array($payload['data'] ?? null) ? $payload['data'] : [];    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function request(string $path, array $data): array
    {
        $config = config('services.semar_betul');

        $response = $this->semarBetulRequest()
            ->asJson()
            ->post(rtrim((string) $config['base_url'], '/') . $path, $data);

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
            return 'Semar Betul menolak permintaan (HTTP ' . $response->status() . ').';
        }

        return (string) $payload['info'];
    }
}
