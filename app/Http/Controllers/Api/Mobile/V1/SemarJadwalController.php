<?php

namespace App\Http\Controllers\Api\Mobile\V1;

use App\Http\Controllers\Controller;
use App\Models\Faskes;
use App\Models\User;
use App\Services\SemarBetulJadwalService;
use App\Support\ApiResponse;
use App\Support\MobileAccessScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Bridging jadwal pengambilan obat Semar Betul untuk tab Faskes.
 */
class SemarJadwalController extends Controller
{
    private const STATUSES = [
        'terjadwal',
        'terrealisasi',
        'gagal',
        'pindah',
        'obat terakhir',
        'meninggal',
        'putus obat',
    ];

    private const REALISASI_STATUSES = [
        'terrealisasi',
        'gagal',
        'pindah',
        'obat terakhir',
        'meninggal',
        'putus obat',
    ];

    public function index(Request $request, SemarBetulJadwalService $semarBetul): JsonResponse
    {
        if (! $this->canAccessFaskes($request)) {
            return response()->json(ApiResponse::error('Anda tidak memiliki akses domain FASKES.', [], 403), 403);
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(array_merge(['semua'], self::STATUSES))],
            'search' => ['nullable', 'string', 'max:100'],
            'dari' => ['nullable', 'date_format:Y-m-d'],
            'sampai' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:dari'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'in:10,20,25,50'],
        ]);

        $perPage = in_array((int) ($validated['per_page'] ?? 20), [10, 20, 25, 50], true)
            ? (int) ($validated['per_page'] ?? 20)
            : 20;

        $status = $validated['status'] ?? 'semua';
        $faskesName = $this->faskesScopeName($request->user());

        if ($faskesName === null) {
            return response()->json(ApiResponse::success(
                'Daftar jadwal pengambilan obat.',
                [],
                [
                    'status' => $status,
                    'current_page' => 1,
                    'last_page' => 1,
                    'per_page' => $perPage,
                    'total' => 0,
                ],
            ));
        }

        try {
            $result = $semarBetul->daftar([
                'status' => $status,
                'search' => $validated['search'] ?? '',
                'dari' => $validated['dari'] ?? null,
                'sampai' => $validated['sampai'] ?? null,
                'faskes' => $faskesName,
                'page' => $validated['page'] ?? 1,
                'per_page' => $perPage,
            ]);
        } catch (RuntimeException $e) {
            return response()->json(ApiResponse::error($e->getMessage(), [], 502), 502);
        }

        $meta = $result['meta'];

        return response()->json(ApiResponse::success(
            'Daftar jadwal pengambilan obat.',
            $result['data'],
            [
                'status' => $meta['status'] ?? $status,
                'current_page' => (int) ($meta['page'] ?? 1),
                'last_page' => (int) ($meta['total_pages'] ?? 1),
                'per_page' => (int) ($meta['per_page'] ?? $perPage),
                'total' => (int) ($meta['total'] ?? 0),
            ],
        ));
    }

    public function store(Request $request, SemarBetulJadwalService $semarBetul): JsonResponse
    {
        if (! $this->canAccessFaskes($request)) {
            return response()->json(ApiResponse::error('Anda tidak memiliki akses domain FASKES.', [], 403), 403);
        }

        $validated = $request->validate([
            'pasien' => ['required', 'string', 'max:50'],
            'pengambilan_ke' => ['required', 'integer', 'min:1'],
            'rencana' => ['required', 'date_format:Y-m-d'],
        ]);

        $faskesName = $this->faskesScopeName($request->user());

        if ($faskesName === null) {
            return response()->json(ApiResponse::error('Akun Anda belum terhubung ke faskes.', [], 403), 403);
        }

        try {
            $created = $semarBetul->tambah(array_merge($validated, [
                'faskes' => $faskesName,
            ]));
        } catch (RuntimeException $e) {
            return response()->json(ApiResponse::error($e->getMessage(), [], 422), 422);
        }

        return response()->json(
            ApiResponse::success('Jadwal pengambilan obat berhasil ditambahkan.', $created),
            201,
        );
    }

    public function show(
        Request $request,
        int $jadwal,
        SemarBetulJadwalService $semarBetul,
    ): JsonResponse {        if (! $this->canAccessFaskes($request)) {
            return response()->json(ApiResponse::error('Anda tidak memiliki akses domain FASKES.', [], 403), 403);
        }

        try {
            $detail = $semarBetul->detail($jadwal);
        } catch (RuntimeException $e) {
            return response()->json(ApiResponse::error($e->getMessage(), [], 502), 502);
        }

        if ($detail === null || ! $this->recordInScope($request->user(), $detail)) {
            return response()->json(ApiResponse::error('Jadwal pengambilan obat tidak ditemukan.', [], 404), 404);
        }

        return response()->json(ApiResponse::success('Detail jadwal pengambilan obat.', $detail));
    }

    public function realisasi(
        Request $request,
        int $jadwal,
        SemarBetulJadwalService $semarBetul,
    ): JsonResponse {
        if (! $this->canAccessFaskes($request)) {
            return response()->json(ApiResponse::error('Anda tidak memiliki akses domain FASKES.', [], 403), 403);
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in(self::REALISASI_STATUSES)],
            'catatan' => ['nullable', 'string', 'max:2000'],
            'realisasi' => ['nullable', 'date_format:Y-m-d'],
            'rencana' => ['nullable', 'required_if:status,terrealisasi', 'date_format:Y-m-d'],
            'faskes_tujuan' => ['nullable', 'required_if:status,pindah', 'string', 'max:100'],
        ]);

        try {
            $detail = $semarBetul->detail($jadwal);
        } catch (RuntimeException $e) {
            return response()->json(ApiResponse::error($e->getMessage(), [], 502), 502);
        }

        if ($detail === null || ! $this->recordInScope($request->user(), $detail)) {
            return response()->json(ApiResponse::error('Jadwal pengambilan obat tidak ditemukan.', [], 404), 404);
        }

        try {
            $updated = $semarBetul->realisasi(array_merge($validated, [
                'id_jadwal' => $jadwal,
            ]));
        } catch (RuntimeException $e) {
            return response()->json(ApiResponse::error($e->getMessage(), [], 422), 422);
        }

        return response()->json(ApiResponse::success(
            'Jadwal pengambilan obat berhasil diperbarui.',
            $updated,
        ));
    }

    /**
     * Master faskes Semar Betul untuk pilihan faskes tujuan saat pindah.
     */
    public function faskes(Request $request, SemarBetulJadwalService $semarBetul): JsonResponse
    {
        if (! $this->canAccessFaskes($request)) {
            return response()->json(ApiResponse::error('Anda tidak memiliki akses domain FASKES.', [], 403), 403);
        }

        try {
            $faskes = $semarBetul->faskes();
        } catch (RuntimeException $e) {
            return response()->json(ApiResponse::error($e->getMessage(), [], 502), 502);
        }

        $items = array_map(function (array $row) {
            $name = trim((string) ($row['name'] ?? ''));

            return [
                'kode' => (string) ($row['kode'] ?? ''),
                'name' => $name === 'Luar Kota' ? 'Luar Kota' : $name,
                'is_outside_city' => ($row['kode'] ?? '') === 'xxx',
            ];
        }, $faskes);

        return response()->json(ApiResponse::success(
            'Daftar faskes pengambilan obat.',
            $items,
        ));
    }

    private function canAccessFaskes(Request $request): bool
    {
        return (bool) MobileAccessScope::accessMatrix($request->user())['can_access_faskes'];
    }

    private function faskesScopeName(User $user): ?string
    {
        $roles = collect(MobileAccessScope::roles($user));

        if ($roles->contains('admin')) {
            return '';
        }

        $faskesId = $user->faskes_id ?? $user->puskesmas?->faskes_id;
        $name = $faskesId ? Faskes::query()->whereKey($faskesId)->value('name') : null;

        return filled($name) ? (string) $name : null;
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function recordInScope(User $user, array $record): bool
    {
        $scopeName = $this->faskesScopeName($user);

        if ($scopeName === null) {
            return false;
        }

        if ($scopeName === '') {
            return true;
        }

        return mb_strtolower(trim((string) ($record['faskes'] ?? '')))
            === mb_strtolower(trim($scopeName));
    }
}
