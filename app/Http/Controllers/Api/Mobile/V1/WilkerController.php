<?php

namespace App\Http\Controllers\Api\Mobile\V1;

use App\Http\Controllers\Controller;
use App\Models\Pasien;
use App\Models\VisitResult;
use App\Services\SemarBetulService;
use App\Support\ApiResponse;
use App\Support\MobileAccessScope;
use App\Support\MobilePatientTransformer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use RuntimeException;

class WilkerController extends Controller
{
    public function patients(Request $request): JsonResponse
    {
        $access = MobileAccessScope::accessMatrix($request->user());

        if (!$access['can_access_wilker']) {
            return response()->json(ApiResponse::error('Anda tidak memiliki akses domain WILKER.', [], 403), 403);
        }

        $request->validate([
            'without_visit_type' => 'nullable|in:investigasi_kasus,kunjungan_rumah,kunjungan_mangkir',
            'mangkir_patients' => 'nullable|boolean',
        ]);

        $perPage = in_array((int) $request->input('per_page', 10), [10, 25, 50], true)
            ? (int) $request->input('per_page', 10)
            : 10;

        $query = MobileAccessScope::scopeWilkerPatients(MobileAccessScope::pasienBaseQuery(), $request->user())
            ->when($request->filled('without_visit_type'), function ($q) use ($request) {
                $visitType = (string) $request->input('without_visit_type');
                $q->whereDoesntHave('visitResults', fn ($visit) => $visit->where('visit_type', $visitType));
            })
            ->when($request->boolean('mangkir_patients'), function ($q) {
                // Pasien mangkir: memiliki jadwal pengambilan obat yang sudah lewat
                // namun belum direalisasikan (menunggu / putus obat).
                $q->whereHas('medicationPickups', function ($pickup) {
                    $pickup->whereDate('scheduled_date', '<', now()->toDateString())
                        ->where(function ($inner) {
                            $inner->whereNull('status')
                                ->orWhereIn('status', ['menunggu', 'putus_obat']);
                        });
                });
            })
            ->when($request->filled('search'), function ($q) use ($request) {
                $search = (string) $request->input('search');
                $q->where(function ($inner) use ($search) {
                    $inner->where('name', 'like', "%{$search}%")
                        ->orWhere('nik', 'like', "%{$search}%")
                        ->orWhere('address', 'like', "%{$search}%");
                });
            })
            ->latest()
            ->paginate($perPage)
            ->through(function ($pasien) {
                return [
                    'id' => $pasien->id,
                    'name' => $pasien->name,
                    'nik' => $pasien->nik,
                    'address' => $pasien->address,
                    'coordinates' => $pasien->coordinates,
                    'kecamatan' => $pasien->kecamatan?->name,
                    'kelurahan' => $pasien->kelurahan?->name,
                    'puskesmas' => $pasien->puskesmas?->name,
                ];
            });

        return response()->json(ApiResponse::paginated('Daftar pasien domain WILKER.', $query));
    }

    /**
     * Daftar pasien dari Bridging API Semar Betul untuk pemilihan pasien IKAS.
     *
     * Endpoint sumber tidak mendukung search, sehingga SemarBetulService
     * menarik (dan meng-cache) seluruh kunjungan tahun terpilih, lalu filter
     * nama/NIK serta pagination dilakukan di sini.
     */
    public function semarPatients(Request $request, SemarBetulService $semarBetul): JsonResponse
    {
        $access = MobileAccessScope::accessMatrix($request->user());

        if (!$access['can_access_wilker']) {
            return response()->json(ApiResponse::error('Anda tidak memiliki akses domain WILKER.', [], 403), 403);
        }

        $request->validate([
            'tahun' => 'nullable|integer|between:2020,' . (now()->year + 1),
            'search' => 'nullable|string|max:100',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|in:10,20,25,50',
        ]);

        $tahun = (int) $request->input('tahun', now()->year);
        $search = trim((string) $request->input('search', ''));
        $perPage = in_array((int) $request->input('per_page', 20), [10, 20, 25, 50], true)
            ? (int) $request->input('per_page', 20)
            : 20;

        try {
            $patients = $semarBetul->patients($tahun);
        } catch (RuntimeException $e) {
            return response()->json(
                ApiResponse::error('Gagal mengambil data Semar Betul: ' . $e->getMessage(), [], 502),
                502,
            );
        }

        if ($search !== '') {
            $needle = mb_strtolower($search);
            $patients = $patients->filter(function (array $pasien) use ($needle) {
                return str_contains(mb_strtolower((string) $pasien['name']), $needle)
                    || str_contains((string) $pasien['nik'], $needle);
            })->values();
        }

        $patients = $patients->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();

        // Pasien lokal dicocokkan lewat NIK lengkap (16 digit).
        $localByNik = Pasien::query()
            ->whereIn('nik', $patients->pluck('nik')->filter(
                fn ($nik) => preg_match('/^\d{16}$/', (string) $nik) === 1,
            )->unique()->values())
            ->pluck('id', 'nik');

        $ikasPasienIds = VisitResult::query()
            ->where('visit_type', 'investigasi_kasus')
            ->whereIn('pasien_id', $localByNik->values())
            ->pluck('pasien_id')
            ->flip();

        $patients = $patients->map(function (array $pasien) use ($localByNik, $ikasPasienIds, $tahun) {
            $localId = $localByNik->get($pasien['nik']);

            return [
                ...$pasien,
                'tahun' => $tahun,
                'local_pasien_id' => $localId,
                'has_ikas' => $localId !== null && $ikasPasienIds->has($localId),
            ];
        });

        $total = $patients->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, (int) $request->input('page', 1)), $lastPage);
        $items = $patients->slice(($page - 1) * $perPage, $perPage)->values();

        $paginator = new LengthAwarePaginator($items, $total, $perPage, $page, [
            'path' => $request->url(),
            'query' => $request->query(),
        ]);

        return response()->json(ApiResponse::paginated('Daftar pasien Semar Betul.', $paginator));
    }

    public function show(Request $request, Pasien $pasien): JsonResponse
    {
        $access = MobileAccessScope::accessMatrix($request->user());

        if (!$access['can_access_wilker']) {
            return response()->json(ApiResponse::error('Anda tidak memiliki akses domain WILKER.', [], 403), 403);
        }

        $patient = MobileAccessScope::scopeWilkerPatients(MobileAccessScope::pasienBaseQuery(), $request->user())
            ->with([
                'kebutuhans:id,pasien_id,jenis_kebutuhan_id,opd_id,jenis_penanganan_id,need_detail,verification_status',
                'kebutuhans.jenisKebutuhan:id,name',
                'kebutuhans.opd:id,name',
                'kebutuhans.jenisPenanganan:id,name',
                'kebutuhans.tindakLanjuts' => fn ($q) => $q->with(['user:id,name,email', 'fotos:id,tindak_lanjut_id,path']),
            ])
            ->whereKey($pasien->id)
            ->first();

        if (!$patient) {
            return response()->json(ApiResponse::error('Data pasien tidak ditemukan.', [], 404), 404);
        }

        return response()->json(ApiResponse::success('Detail pasien domain WILKER.', MobilePatientTransformer::detail($patient)));
    }
}
