<?php

namespace App\Http\Controllers\Api\Mobile\V1;

use App\Http\Controllers\Controller;
use App\Models\Faskes;
use App\Models\Kecamatan;
use App\Models\Kelurahan;
use App\Models\Pasien;
use App\Models\Puskesmas;
use App\Models\User;
use App\Models\VisitResult;
use App\Services\SemarBetulKunjunganService;
use App\Services\SemarBetulService;
use App\Support\ApiResponse;
use App\Support\MobileAccessScope;
use App\Support\MobilePatientTransformer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;
use RuntimeException;

class WilkerController extends Controller
{
    public function patients(Request $request): JsonResponse
    {
        $access = MobileAccessScope::accessMatrix($request->user());

        if (! $access['can_access_wilker']) {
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
     * Daftar pasien dari Bridging API Semar Betul untuk pemilihan pasien.
     *
     * `scope=faskes` membatasi pasien ke faskes user (dipakai tab Faskes),
     * `scope=wilker` memakai daftar Semar Betul tanpa filter wilayah karena
     * endpoint sumber tidak mendukung filter wilayah.
     */
    public function semarPatients(Request $request, SemarBetulService $semarBetul): JsonResponse
    {
        $validated = $request->validate([
            'scope' => ['nullable', Rule::in(['faskes', 'wilker'])],
            'tahun' => 'nullable|integer|between:2020,'.(now()->year + 1),
            'search' => 'nullable|string|max:100',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|in:10,20,25,50',
        ]);

        $scope = $validated['scope'] ?? 'wilker';

        if (! $this->scopeAllowed($request, $scope)) {
            $domain = $scope === 'faskes' ? 'FASKES' : 'WILKER';

            return response()->json(ApiResponse::error('Anda tidak memiliki akses domain '.$domain.'.', [], 403), 403);
        }

        $tahun = (int) ($validated['tahun'] ?? now()->year);
        $search = trim((string) ($validated['search'] ?? ''));
        $perPage = in_array((int) ($validated['per_page'] ?? 20), [10, 20, 25, 50], true)
            ? (int) ($validated['per_page'] ?? 20)
            : 20;
        $requestedPage = max(1, (int) ($validated['page'] ?? 1));

        if ($scope === 'wilker') {
            $roles = collect(MobileAccessScope::roles($request->user()));
            $hasRegionalRole = $roles->contains('puskesmas')
                || $roles->contains('kecamatan')
                || $roles->contains('kelurahan');

            // Role wilayah dibatasi sesuai wilayahnya; role lain (mis.
            // epidemiolog) tetap melihat seluruh daftar seperti sebelumnya.
            $scopeFilters = (! $roles->contains('admin') && $hasRegionalRole)
                ? $this->semarVisitScopeFilters($request->user(), $scope)
                : [];
        } else {
            $scopeFilters = $this->semarVisitScopeFilters($request->user(), $scope);
        }

        $items = collect();
        $total = 0;
        $page = 1;

        if ($scopeFilters !== null) {
            $filters = $scopeFilters;
            if ($search !== '') {
                $filters['search'] = $search;
            }

            try {
                $result = $semarBetul->paginate($tahun, $filters, $requestedPage, $perPage);
            } catch (RuntimeException $e) {
                return response()->json(
                    ApiResponse::error('Gagal mengambil data Semar Betul: '.$e->getMessage(), [], 502),
                    502,
                );
            }

            $total = $result['total'];
            $lastPage = max(1, (int) ceil($total / $perPage));
            $page = min($requestedPage, $lastPage);

            if ($page !== $requestedPage && $total > 0) {
                try {
                    $result = $semarBetul->paginate($tahun, $filters, $page, $perPage);
                } catch (RuntimeException $e) {
                    return response()->json(
                        ApiResponse::error('Gagal mengambil data Semar Betul: '.$e->getMessage(), [], 502),
                        502,
                    );
                }
            }

            $items = $result['data'];
        }

        // Pasien lokal dicocokkan lewat NIK lengkap (16 digit) untuk halaman ini saja.
        $localByNik = Pasien::query()
            ->whereIn('nik', $items->pluck('nik')->filter(
                fn ($nik) => preg_match('/^\d{16}$/', (string) $nik) === 1,
            )->unique()->values())
            ->pluck('id', 'nik');

        $ikasPasienIds = VisitResult::query()
            ->where('visit_type', 'investigasi_kasus')
            ->whereIn('pasien_id', $localByNik->values())
            ->pluck('pasien_id')
            ->flip();

        $items = $items->map(function (array $pasien) use ($localByNik, $ikasPasienIds, $tahun) {
            $localId = $localByNik->get($pasien['nik']);

            return [
                ...$pasien,
                'tahun' => $tahun,
                'local_pasien_id' => $localId,
                'has_ikas' => $localId !== null && $ikasPasienIds->has($localId),
            ];
        });

        $paginator = new LengthAwarePaginator($items, $total, $perPage, $page, [
            'path' => $request->url(),
            'query' => $request->query(),
        ]);

        return response()->json(ApiResponse::paginated('Daftar pasien Semar Betul.', $paginator));
    }

    public function semarVisitCandidates(Request $request, SemarBetulKunjunganService $semarBetul): JsonResponse
    {
        if (! $this->canAccessWilker($request)) {
            return response()->json(ApiResponse::error('Anda tidak memiliki akses domain WILKER.', [], 403), 403);
        }

        $validated = $request->validate([
            'jenis' => ['required', Rule::in(['kasus', 'mangkir', 'putus_obat'])],
            'search' => ['nullable', 'string', 'max:100'],
            'dari' => ['nullable', 'date_format:Y-m-d'],
            'sampai' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:dari'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'in:10,20,25,50'],
        ]);

        $perPage = in_array((int) ($validated['per_page'] ?? 20), [10, 20, 25, 50], true)
            ? (int) ($validated['per_page'] ?? 20)
            : 20;

        $scopeFilters = $this->semarVisitScopeFilters($request->user(), 'wilker');

        if ($scopeFilters === null) {
            return response()->json(ApiResponse::success(
                'Daftar pasien kandidat kunjungan.',
                [],
                [
                    'current_page' => 1,
                    'last_page' => 1,
                    'per_page' => $perPage,
                    'total' => 0,
                    'jenis' => $validated['jenis'],
                ],
            ));
        }

        try {
            $result = $semarBetul->pasienKandidat(array_merge($scopeFilters, [
                'jenis' => $validated['jenis'],
                'search' => $validated['search'] ?? '',
                'dari' => $validated['dari'] ?? null,
                'sampai' => $validated['sampai'] ?? null,
                'page' => $validated['page'] ?? 1,
                'per_page' => $perPage,
            ]));
        } catch (RuntimeException $e) {
            return response()->json(ApiResponse::error($e->getMessage(), [], 502), 502);
        }

        $meta = $result['meta'];
        $tahun = (int) now()->year;

        $items = array_map(function (array $row) use ($tahun) {
            $nik = preg_replace('/[^0-9*]/', '', trim((string) ($row['nik'] ?? ''))) ?? '';

            return [
                'semar_pasien_code' => (string) ($row['pasien'] ?? ''),
                'name' => trim((string) ($row['name'] ?? '-')) ?: '-',
                'nik' => $nik,
                'nik_complete' => preg_match('/^\d{16}$/', $nik) === 1,
                'has_ikas' => false,
                'tahun' => $tahun,
                'age' => $row['age'] ?? null,
                'gender' => $row['gender'] ?? null,
                'puskesmas' => $row['puskesmas'] ?? null,
                'faskes' => $row['faskes'] ?? null,
                'kecamatan' => $row['kecamatan'] ?? null,
                'kelurahan' => $row['kelurahan'] ?? null,
                'address' => $row['address'] ?? null,
                'tgl_kunjungan' => $row['rencana'] ?? ($row['date_start'] ?? null),
                'rencana' => $row['rencana'] ?? null,
                'pengambilan_ke' => $row['pengambilan_ke'] ?? null,
            ];
        }, $result['data']);

        return response()->json(ApiResponse::success(
            'Daftar pasien kandidat kunjungan.',
            $items,
            [
                'current_page' => (int) ($meta['page'] ?? 1),
                'last_page' => (int) ($meta['total_pages'] ?? 1),
                'per_page' => (int) ($meta['per_page'] ?? $perPage),
                'total' => (int) ($meta['total'] ?? 0),
                'from' => $meta['from'] ?? null,
                'to' => $meta['to'] ?? null,
                'jenis' => $validated['jenis'],
            ],
        ));
    }

    /**
     * Daftar hasil kunjungan Semar Betul per jenis
     * (kasus, rumah, mangkir, putus_obat) dengan pencarian nama/NIK.
     *
     * `scope=faskes` membatasi ke faskes user (tab Faskes), `scope=wilker`
     * ke puskesmas/kecamatan/kelurahan user (tab Wilker). Admin melihat semua.
     */
    public function semarVisits(Request $request, SemarBetulKunjunganService $semarBetul): JsonResponse
    {
        $validated = $request->validate([
            'jenis' => ['required', Rule::in(SemarBetulKunjunganService::JENIS)],
            'scope' => ['nullable', Rule::in(['faskes', 'wilker'])],
            'search' => ['nullable', 'string', 'max:100'],
            'tahun' => ['nullable', 'integer', 'between:2015,'.(now()->year + 1)],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'in:10,20,25,50'],
        ]);

        $scope = $validated['scope'] ?? 'wilker';
        $access = MobileAccessScope::accessMatrix($request->user());
        $allowed = $scope === 'faskes'
            ? (bool) ($access['can_access_faskes'] ?? false)
            : (bool) ($access['can_access_wilker'] ?? false);

        if (! $allowed) {
            $domain = $scope === 'faskes' ? 'FASKES' : 'WILKER';

            return response()->json(ApiResponse::error('Anda tidak memiliki akses domain '.$domain.'.', [], 403), 403);
        }

        $perPage = in_array((int) ($validated['per_page'] ?? 20), [10, 20, 25, 50], true)
            ? (int) ($validated['per_page'] ?? 20)
            : 20;

        $scopeFilters = $this->semarVisitScopeFilters($request->user(), $scope);

        if ($scopeFilters === null) {
            return response()->json(ApiResponse::success(
                'Daftar hasil kunjungan Semar Betul.',
                [],
                [
                    'current_page' => 1,
                    'last_page' => 1,
                    'per_page' => $perPage,
                    'total' => 0,
                    'from' => null,
                    'to' => null,
                    'jenis' => $validated['jenis'],
                ],
            ));
        }

        try {
            $result = $semarBetul->daftar($validated['jenis'], array_merge($scopeFilters, [
                'search' => $validated['search'] ?? '',
                'tahun' => $validated['tahun'] ?? null,
                'page' => $validated['page'] ?? 1,
                'per_page' => $perPage,
            ]));
        } catch (RuntimeException $e) {
            return response()->json(ApiResponse::error($e->getMessage(), [], 502), 502);
        }

        $meta = $result['meta'];

        return response()->json(ApiResponse::success(
            'Daftar hasil kunjungan Semar Betul.',
            $result['data'],
            [
                'current_page' => (int) ($meta['page'] ?? 1),
                'last_page' => (int) ($meta['total_pages'] ?? 1),
                'per_page' => (int) ($meta['per_page'] ?? $perPage),
                'total' => (int) ($meta['total'] ?? 0),
                'from' => $meta['from'] ?? null,
                'to' => $meta['to'] ?? null,
                'jenis' => $validated['jenis'],
            ],
        ));
    }

    public function semarVisitOptions(Request $request, SemarBetulKunjunganService $semarBetul): JsonResponse
    {
        if (! $this->canAccessWilker($request)) {
            return response()->json(ApiResponse::error('Anda tidak memiliki akses domain WILKER.', [], 403), 403);
        }

        $validated = $request->validate([
            'jenis' => ['required', Rule::in(SemarBetulKunjunganService::JENIS)],
        ]);

        try {
            $options = $semarBetul->opsi($validated['jenis']);
        } catch (RuntimeException $e) {
            return response()->json(ApiResponse::error($e->getMessage(), [], 502), 502);
        }

        return response()->json(ApiResponse::success('Opsi form kunjungan Semar Betul.', $options));
    }

    public function semarVisitDetail(
        Request $request,
        string $jenis,
        int $id,
        SemarBetulKunjunganService $semarBetul,
    ): JsonResponse {
        $scope = $this->requestedScope($request);

        if (! $this->scopeAllowed($request, $scope)) {
            return response()->json(ApiResponse::error('Anda tidak memiliki akses ke data ini.', [], 403), 403);
        }

        if (! in_array($jenis, SemarBetulKunjunganService::JENIS, true)) {
            return response()->json(ApiResponse::error('Jenis kunjungan tidak valid.', [], 422), 422);
        }

        try {
            $detail = $semarBetul->detail($jenis, $id);
        } catch (RuntimeException $e) {
            return response()->json(ApiResponse::error($e->getMessage(), [], 502), 502);
        }

        if ($detail === null || ! $this->recordInScope($request->user(), $scope, $detail)) {
            return response()->json(ApiResponse::error('Data kunjungan tidak ditemukan.', [], 404), 404);
        }

        return response()->json(ApiResponse::success('Detail kunjungan Semar Betul.', $detail));
    }

    public function storeSemarVisit(Request $request, SemarBetulKunjunganService $semarBetul): JsonResponse
    {
        if (! $this->canAccessWilker($request)) {
            return response()->json(ApiResponse::error('Anda tidak memiliki akses domain WILKER.', [], 403), 403);
        }

        $validated = $this->validateSemarVisit($request);

        try {
            $result = $semarBetul->simpan($validated);
        } catch (RuntimeException $e) {
            return response()->json(ApiResponse::error($e->getMessage(), [], 502), 502);
        }

        return response()->json(
            ApiResponse::success('Hasil kunjungan berhasil disimpan.', $result),
            201,
        );
    }

    public function updateSemarVisit(
        Request $request,
        string $jenis,
        int $id,
        SemarBetulKunjunganService $semarBetul,
    ): JsonResponse {
        $scope = $this->requestedScope($request);

        if (! $this->scopeAllowed($request, $scope)) {
            return response()->json(ApiResponse::error('Anda tidak memiliki akses ke data ini.', [], 403), 403);
        }

        if (! in_array($jenis, SemarBetulKunjunganService::JENIS, true)) {
            return response()->json(ApiResponse::error('Jenis kunjungan tidak valid.', [], 422), 422);
        }

        try {
            $existing = $semarBetul->detail($jenis, $id);
        } catch (RuntimeException $e) {
            return response()->json(ApiResponse::error($e->getMessage(), [], 502), 502);
        }

        if ($existing === null || ! $this->recordInScope($request->user(), $scope, $existing)) {
            return response()->json(ApiResponse::error('Data kunjungan tidak ditemukan.', [], 404), 404);
        }

        $validated = $this->validateSemarVisit($request, false);
        $validated['jenis'] = $jenis;
        $validated['id'] = $id;

        try {
            $result = $semarBetul->ubah($validated);
        } catch (RuntimeException $e) {
            return response()->json(ApiResponse::error($e->getMessage(), [], 502), 502);
        }

        return response()->json(ApiResponse::success('Hasil kunjungan berhasil diperbarui.', $result));
    }

    public function destroySemarVisit(
        Request $request,
        string $jenis,
        int $id,
        SemarBetulKunjunganService $semarBetul,
    ): JsonResponse {
        $scope = $this->requestedScope($request);

        if (! $this->scopeAllowed($request, $scope)) {
            return response()->json(ApiResponse::error('Anda tidak memiliki akses ke data ini.', [], 403), 403);
        }

        if (! in_array($jenis, SemarBetulKunjunganService::JENIS, true)) {
            return response()->json(ApiResponse::error('Jenis kunjungan tidak valid.', [], 422), 422);
        }

        try {
            $existing = $semarBetul->detail($jenis, $id);
        } catch (RuntimeException $e) {
            return response()->json(ApiResponse::error($e->getMessage(), [], 502), 502);
        }

        if ($existing === null || ! $this->recordInScope($request->user(), $scope, $existing)) {
            return response()->json(ApiResponse::error('Data kunjungan tidak ditemukan.', [], 404), 404);
        }

        try {
            $semarBetul->hapus($jenis, $id);
        } catch (RuntimeException $e) {
            return response()->json(ApiResponse::error($e->getMessage(), [], 502), 502);
        }

        return response()->json(ApiResponse::success('Hasil kunjungan berhasil dihapus.'));
    }

    /**
     * @return array<string, mixed>
     */
    private function validateSemarVisit(Request $request, bool $requireRequired = true): array
    {
        $required = $requireRequired ? 'required' : 'sometimes';

        return $request->validate([
            'jenis' => $requireRequired ? ['required', Rule::in(SemarBetulKunjunganService::JENIS)] : ['sometimes'],
            'pasien' => [$required, 'string', 'max:50'],
            'tgl_kunjungan' => [$required, 'date_format:Y-m-d'],
            'tgl_mangkir' => ['nullable', 'date_format:Y-m-d'],
            'tgl_info' => ['nullable', 'date_format:Y-m-d'],
            'status_investigasi' => ['nullable', 'string', 'max:100'],
            'nama_resp' => ['nullable', 'string', 'max:255'],
            'hub_resp' => ['nullable', 'string', 'max:100'],
            'metode' => ['nullable', 'string', 'max:100'],
            'penyebab' => ['nullable', 'string', 'max:100'],
            'kesimpulan' => ['nullable', 'string', 'max:100'],
            'rencana_lanjut' => ['nullable', 'date_format:Y-m-d'],
            'rtl' => ['nullable', 'string', 'max:2000'],
            'kunjungan_ke' => ['nullable', 'integer', 'min:1'],
            'mangkir' => ['nullable', 'string', 'max:50'],
            'keadaan_umum' => ['nullable', 'string', 'max:50'],
            'keterangan' => ['nullable', 'string', 'max:2000'],
            'jadwal' => ['nullable', 'string', 'max:50'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'long' => ['nullable', 'numeric', 'between:-180,180'],
        ]);
    }

    private function canAccessWilker(Request $request): bool
    {
        return (bool) MobileAccessScope::accessMatrix($request->user())['can_access_wilker'];
    }

    private function requestedScope(Request $request): string
    {
        return $request->input('scope') === 'faskes' ? 'faskes' : 'wilker';
    }

    private function scopeAllowed(Request $request, string $scope): bool
    {
        $access = MobileAccessScope::accessMatrix($request->user());

        return $scope === 'faskes'
            ? (bool) ($access['can_access_faskes'] ?? false)
            : (bool) ($access['can_access_wilker'] ?? false);
    }

    /**
     * Filter nama faskes/wilayah sesuai peran user. Admin mendapat array
     * kosong (tanpa filter); null berarti user tidak punya cakupan data.
     *
     * @return array<string, string>|null
     */
    private function semarVisitScopeFilters(User $user, string $scope): ?array
    {
        $roles = collect(MobileAccessScope::roles($user));

        if ($roles->contains('admin')) {
            return [];
        }

        if ($scope === 'faskes') {
            $faskesId = $user->faskes_id ?? $user->puskesmas?->faskes_id;
            $name = $faskesId ? Faskes::query()->whereKey($faskesId)->value('name') : null;

            return filled($name) ? ['faskes' => (string) $name] : null;
        }

        if ($roles->contains('puskesmas') && $user->puskesmas_id) {
            $name = Puskesmas::query()->whereKey($user->puskesmas_id)->value('name');

            return filled($name) ? ['puskesmas' => (string) $name] : null;
        }

        if ($roles->contains('kecamatan') && $user->kecamatan_id) {
            $name = Kecamatan::query()->whereKey($user->kecamatan_id)->value('name');

            return filled($name) ? ['kecamatan' => (string) $name] : null;
        }

        if ($roles->contains('kelurahan') && $user->kelurahan_id) {
            $name = Kelurahan::query()->whereKey($user->kelurahan_id)->value('name');

            return filled($name) ? ['kelurahan' => (string) $name] : null;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function recordInScope(User $user, string $scope, array $record): bool
    {
        $filters = $this->semarVisitScopeFilters($user, $scope);

        if ($filters === null) {
            return false;
        }

        if ($filters === []) {
            return true;
        }

        $fieldMap = [
            'faskes' => 'faskes',
            'puskesmas' => 'puskesmas',
            'kecamatan' => 'kecamatan',
            'kelurahan' => 'village',
        ];

        foreach ($filters as $key => $value) {
            $actual = (string) ($record[$fieldMap[$key] ?? $key] ?? '');
            if (mb_strtolower(trim($actual)) !== mb_strtolower(trim($value))) {
                return false;
            }
        }

        return true;
    }

    public function show(Request $request, Pasien $pasien): JsonResponse
    {
        $access = MobileAccessScope::accessMatrix($request->user());

        if (! $access['can_access_wilker']) {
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

        if (! $patient) {
            return response()->json(ApiResponse::error('Data pasien tidak ditemukan.', [], 404), 404);
        }

        return response()->json(ApiResponse::success('Detail pasien domain WILKER.', MobilePatientTransformer::detail($patient)));
    }
}
