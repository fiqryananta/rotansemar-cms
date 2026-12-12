<?php

namespace App\Services;

use App\Services\Concerns\BuildsSemarBetulRequest;
use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * Klien Bridging API Penyuluhan Semar Betul.
 *
 * Sumber: form `penyuluhan/form/tambah` dan halaman list penyuluhan pada
 * aplikasi Semar Betul. Semua permintaan memakai HTTP Basic yang sama
 * dengan bridging API Kunjungan (config services.semar_betul).
 */
class SemarBetulPenyuluhanService
{
    use BuildsSemarBetulRequest;

    /**
     * Daftar kegiatan penyuluhan.
     *
     * @param  array<string, mixed>  $filters
     * @return array{data: array<int, array<string, mixed>>, meta: array<string, mixed>}
     */
    public function activities(array $filters): array
    {
        $payload = $this->request('post', '/penyuluhan', $filters);

        return [
            'data' => is_array($payload['data'] ?? null) ? $payload['data'] : [],
            'meta' => is_array($payload['meta'] ?? null) ? $payload['meta'] : [],
        ];
    }

    /**
     * Simpan kegiatan penyuluhan baru.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function create(array $data): array
    {
        $payload = $this->request('post', '/penyuluhan/simpan', $data);

        return is_array($payload['data'] ?? null) ? $payload['data'] : [];
    }

    /**
     * Perbarui kegiatan penyuluhan.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function update(array $data): array
    {
        $payload = $this->request('post', '/penyuluhan/ubah', $data);

        return is_array($payload['data'] ?? null) ? $payload['data'] : [];
    }

    /**
     * Hapus kegiatan penyuluhan.
     *
     * @return array<string, mixed>
     */
    public function destroy(int $id): array
    {
        $payload = $this->request('post', '/penyuluhan/hapus', [
            'id_penyuluhan' => $id,
        ]);

        return is_array($payload['data'] ?? null) ? $payload['data'] : [];
    }

    /**
     * Opsi dropdown form + master kelurahan.
     *
     * @return array<string, mixed>
     */
    public function options(): array
    {
        $payload = $this->request('get', '/penyuluhan/opsi');

        return is_array($payload['data'] ?? null) ? $payload['data'] : [];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, array $data = []): array
    {
        $config = config('services.semar_betul');

        $client = $this->semarBetulRequest();

        $url = rtrim((string) $config['base_url'], '/').$path;

        $response = $method === 'get'
            ? $client->get($url)
            : $client->asJson()->post($url, $data);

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

        $message = (string) $payload['info'];
        $errors = $payload['meta']['errors'] ?? null;

        if (is_array($errors) && $errors !== []) {
            $details = implode(' ', array_map(
                static fn ($item) => is_array($item) ? implode(' ', $item) : (string) $item,
                $errors,
            ));

            return trim($message.' '.$details);
        }

        return $message;
    }
}
