<?php

namespace App\Http\Controllers\Api\Mobile\V1;

use App\Http\Controllers\Controller;
use App\Services\SemarBetulPenyuluhanService;
use App\Support\ApiResponse;
use App\Support\MobileAccessScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Bridging penyuluhan Semar Betul untuk aplikasi mobile.
 *
 * Endpoint:
 *   GET  /api/mobile/v1/semar/penyuluhan/options
 *   GET  /api/mobile/v1/semar/penyuluhan
 *   POST /api/mobile/v1/semar/penyuluhan (multipart, foto[])
 *
 * Data list & tambah diteruskan ke API Semar Betul. Foto disimpan pada
 * storage rotansemar-app; Semar Betul hanya menerima URL referensinya.
 */
class SemarPenyuluhanController extends Controller
{
    private const MEDIA_OPTIONS = [
        'Media Cetak',
        'Media Audio',
        'Media Audio Visual',
    ];

    public function index(Request $request, SemarBetulPenyuluhanService $semarBetul): JsonResponse
    {
        if (! $this->canAccessWilker($request)) {
            return response()->json(ApiResponse::error('Anda tidak memiliki akses domain WILKER.', [], 403), 403);
        }

        $validated = $request->validate([
            'dari' => ['nullable', 'date_format:Y-m-d'],
            'sampai' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:dari'],
            'search' => ['nullable', 'string', 'max:100'],
            'kelurahan' => ['nullable', 'string', 'max:20'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        try {
            // Tanpa filter tanggal dari mobile, jangan memakai now() UTC
            // (app timezone UTC) karena antara 00:00-06:59 WIB tanggal UTC
            // masih kemarin, sehingga data yang baru diisi bisa terlewat.
            // Pakai tanggal WIB dan rentang lebar agar data yang sudah masuk
            // ke Semar Betul tetap tampil.
            $dari = $validated['dari'] ?? '2015-01-01';
            $sampai = $validated['sampai'] ?? now('Asia/Jakarta')->format('Y-m-d');

            $result = $semarBetul->activities([
                'dari' => $dari,
                'sampai' => $sampai,
                'search' => $validated['search'] ?? null,
                'kelurahan' => $validated['kelurahan'] ?? null,
                'page' => $validated['page'] ?? 1,
                'per_page' => $validated['per_page'] ?? 10,
            ]);
        } catch (RuntimeException $e) {
            return response()->json(ApiResponse::error($e->getMessage(), [], 502), 502);
        }

        $meta = $result['meta'];

        return response()->json(ApiResponse::success(
            'Daftar kegiatan penyuluhan (Semar Betul).',
            array_map(
                fn ($row) => is_array($row)
                    ? array_merge($row, ['foto' => $this->photoUrls($row['foto'] ?? null)])
                    : $row,
                $result['data'],
            ),
            [
                'current_page' => (int) ($meta['page'] ?? 1),
                'last_page' => (int) ($meta['total_pages'] ?? 1),
                'per_page' => (int) ($meta['per_page'] ?? 10),
                'total' => (int) ($meta['total'] ?? 0),
                'from' => $meta['from'] ?? null,
                'to' => $meta['to'] ?? null,
            ],
        ));
    }

    /**
     * Semar Betul menyimpan foto sebagai path filesystem (mis.
     * /var/www/html/tb/...) atau URL penuh. Ubah menjadi URL yang bisa
     * dimuat aplikasi mobile. Bisa berisi beberapa path dipisah koma.
     */
    private function photoUrls(mixed $foto): ?string
    {
        if (! is_string($foto)) {
            return null;
        }

        $value = trim($foto);
        if ($value === '') {
            return null;
        }

        $config = config('services.semar_betul');
        $baseUrl = rtrim((string) ($config['base_url'] ?? ''), '/');
        $publicBase = preg_replace('#/api$#', '', $baseUrl) ?: $baseUrl;

        $urls = [];
        foreach (preg_split('/[,\n]/', $value) ?: [] as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }

            if (preg_match('#^https?://#i', $part)) {
                $urls[] = $part;
                continue;
            }

            // Hapus prefix filesystem server Semar agar menjadi path publik.
            $path = str_replace('/var/www/html/tb', '', $part);
            $urls[] = rtrim($publicBase, '/') . '/' . ltrim($path, '/');
        }

        return $urls === [] ? null : implode(',', $urls);
    }

    public function options(Request $request, SemarBetulPenyuluhanService $semarBetul): JsonResponse
    {
        if (! $this->canAccessWilker($request)) {
            return response()->json(ApiResponse::error('Anda tidak memiliki akses domain WILKER.', [], 403), 403);
        }

        try {
            $options = $semarBetul->options();
        } catch (RuntimeException $e) {
            return response()->json(ApiResponse::error($e->getMessage(), [], 502), 502);
        }

        return response()->json(ApiResponse::success(
            'Opsi form penyuluhan (Semar Betul).',
            $options,
        ));
    }

    public function store(Request $request, SemarBetulPenyuluhanService $semarBetul): JsonResponse
    {
        if (! $this->canAccessWilker($request)) {
            return response()->json(ApiResponse::error('Anda tidak memiliki akses domain WILKER.', [], 403), 403);
        }

        $validated = $request->validate([
            'tanggal' => ['required', 'date_format:Y-m-d'],
            'jam' => ['required', 'string', 'max:50'],
            'pelaksana' => ['required', 'string', 'max:255'],
            'jabatan' => ['required', 'string', 'max:100'],
            'materi' => ['required', 'string', 'max:100'],
            'media' => ['required', Rule::in(self::MEDIA_OPTIONS)],
            'alamat' => ['required', 'string', 'max:255'],
            'kelurahan' => ['required', 'string', 'max:20'],
            'rw' => ['nullable', 'string', 'max:10'],
            'rt' => ['nullable', 'string', 'max:10'],
            'pasien' => ['nullable', 'string', 'max:20'],
            'sasaran' => ['required', 'string', 'max:100'],
            'jumlah' => ['required', 'integer', 'min:1'],
            'lingkup' => ['required', 'string', 'max:100'],
            'deskripsi' => ['required', 'string', 'max:255'],
            'cp' => ['required', 'string', 'max:255'],
            'lat' => ['nullable', 'numeric'],
            'long' => ['nullable', 'numeric'],
            'foto' => ['nullable', 'array', 'max:5'],
            'foto.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        $photoUrls = [];

        foreach ($request->file('foto', []) as $file) {
            $path = $file->store('semar-penyuluhan', 'public');
            $photoUrls[] = Storage::disk('public')->url($path);
        }

        $payload = [
            'tanggal' => $validated['tanggal'],
            'jam' => $validated['jam'],
            'pelaksana' => $validated['pelaksana'],
            'jabatan' => $validated['jabatan'],
            'materi' => $validated['materi'],
            'media' => $validated['media'],
            'alamat' => $validated['alamat'],
            'kelurahan' => $validated['kelurahan'],
            'rw' => $validated['rw'] ?? null,
            'rt' => $validated['rt'] ?? null,
            'pasien' => $validated['pasien'] ?? null,
            'sasaran' => $validated['sasaran'],
            'jumlah' => $validated['jumlah'],
            'lingkup' => $validated['lingkup'],
            'deskripsi' => $validated['deskripsi'],
            'cp' => $validated['cp'],
            'lat' => $validated['lat'] ?? null,
            'long' => $validated['long'] ?? null,
            'foto' => $photoUrls === [] ? null : $this->photoReference($photoUrls[0]),
            'user' => (string) ($request->user()->email ?? $request->user()->name ?? 'mobile'),
        ];

        try {
            $created = $semarBetul->create($payload);
        } catch (RuntimeException $e) {
            return response()->json(ApiResponse::error($e->getMessage(), [], 422), 422);
        }

        return response()->json(ApiResponse::success(
            'Kegiatan penyuluhan berhasil disimpan.',
            [
                'semar' => $created,
                'foto_urls' => $photoUrls,
            ],
        ), 201);
    }

    public function update(
        Request $request,
        int $id,
        SemarBetulPenyuluhanService $semarBetul,
    ): JsonResponse {
        if (! $this->canAccessWilker($request)) {
            return response()->json(ApiResponse::error('Anda tidak memiliki akses domain WILKER.', [], 403), 403);
        }

        $validated = $request->validate([
            'tanggal' => ['required', 'date_format:Y-m-d'],
            'jam' => ['required', 'string', 'max:50'],
            'pelaksana' => ['required', 'string', 'max:255'],
            'jabatan' => ['required', 'string', 'max:100'],
            'materi' => ['required', 'string', 'max:100'],
            'media' => ['required', Rule::in(self::MEDIA_OPTIONS)],
            'alamat' => ['required', 'string', 'max:255'],
            'kelurahan' => ['required', 'string', 'max:20'],
            'rw' => ['nullable', 'string', 'max:10'],
            'rt' => ['nullable', 'string', 'max:10'],
            'pasien' => ['nullable', 'string', 'max:20'],
            'sasaran' => ['required', 'string', 'max:100'],
            'jumlah' => ['required', 'integer', 'min:1'],
            'lingkup' => ['required', 'string', 'max:100'],
            'deskripsi' => ['required', 'string', 'max:255'],
            'cp' => ['required', 'string', 'max:255'],
            'lat' => ['nullable', 'numeric'],
            'long' => ['nullable', 'numeric'],
            'foto' => ['nullable', 'array', 'max:5'],
            'foto.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        $photoUrls = [];
        foreach ($request->file('foto', []) as $file) {
            $path = $file->store('semar-penyuluhan', 'public');
            $photoUrls[] = Storage::disk('public')->url($path);
        }

        $payload = array_merge($validated, [
            'id_penyuluhan' => $id,
            'user' => (string) ($request->user()->email ?? $request->user()->name ?? 'mobile'),
        ]);

        if ($photoUrls !== []) {
            $payload['foto'] = $this->photoReference($photoUrls[0]);
        }

        try {
            $updated = $semarBetul->update($payload);
        } catch (RuntimeException $e) {
            return response()->json(ApiResponse::error($e->getMessage(), [], 422), 422);
        }

        return response()->json(ApiResponse::success(
            'Kegiatan penyuluhan berhasil diperbarui.',
            [
                'semar' => $updated,
                'foto_urls' => $photoUrls,
            ],
        ));
    }

    public function destroy(
        Request $request,
        int $id,
        SemarBetulPenyuluhanService $semarBetul,
    ): JsonResponse {
        if (! $this->canAccessWilker($request)) {
            return response()->json(ApiResponse::error('Anda tidak memiliki akses domain WILKER.', [], 403), 403);
        }

        try {
            $deleted = $semarBetul->destroy($id);
        } catch (RuntimeException $e) {
            return response()->json(ApiResponse::error($e->getMessage(), [], 502), 502);
        }

        return response()->json(ApiResponse::success(
            'Kegiatan penyuluhan berhasil dihapus.',
            $deleted,
        ));
    }

    private function canAccessWilker(Request $request): bool
    {
        $access = MobileAccessScope::accessMatrix($request->user());

        return (bool) ($access['can_access_wilker'] ?? false);
    }

    /**
     * Kolom foto Semar Betul bertipe varbinary(255); simpan URL referensi
     * (maksimum 255 karakter) karena file asli ada di storage rotansemar-app.
     */
    private function photoReference(string $url): string
    {
        if (strlen($url) <= 255) {
            return $url;
        }

        $path = parse_url($url, PHP_URL_PATH);

        return is_string($path) && $path !== ''
            ? substr($path, 0, 255)
            : substr($url, 0, 255);
    }
}
