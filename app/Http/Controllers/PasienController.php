<?php

namespace App\Http\Controllers;

use App\Exports\PasienImportTemplateExport;
use App\Imports\PasienImport;
use App\Models\Faskes;
use App\Models\JenisKebutuhan;
use App\Models\JenisPenanganan;
use App\Models\Kecamatan;
use App\Models\Kelurahan;
use App\Models\Opd;
use App\Models\Pasien;
use App\Models\Pekerjaan;
use App\Models\Puskesmas;
use App\Services\SemarBetulService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;
use RuntimeException;

class PasienController extends Controller
{
    public function index(Request $request, SemarBetulService $semarBetul)
    {
        $search = trim((string) $request->input('search', ''));
        $perPage = in_array((int) $request->input('per_page', 10), [10, 25, 50], true)
            ? (int) $request->input('per_page', 10)
            : 10;
        $tahun = (int) $request->input('tahun', now()->year);
        if ($tahun < 2020 || $tahun > now()->year + 1) {
            $tahun = now()->year;
        }

        // Pasien lokal dipakai untuk menandai pasien Semar yang sudah ada di
        // Rotan Semar dan menampilkan pasien lokal yang tidak ada di Semar.
        $localPasiens = $this->applyPasienScope(Pasien::query(), $request->user())
            ->select([
                'id',
                'name',
                'nik',
                'visit_date',
                'treatment_start_date',
                'faskes_id',
                'puskesmas_id',
                'kecamatan_id',
                'kelurahan_id',
            ])
            ->with([
                'faskes:id,name',
                'puskesmas:id,name',
                'kecamatan:id,name',
                'kelurahan:id,name',
            ])
            ->get();

        $localByNik = $localPasiens
            ->filter(fn (Pasien $pasien) => preg_match('/^\d{16}$/', (string) $pasien->nik) === 1)
            ->keyBy('nik');

        $needle = mb_strtolower($search);
        $localSearch = $search === ''
            ? $localPasiens
            : $localPasiens->filter(fn (Pasien $pasien) => str_contains(mb_strtolower((string) $pasien->name), $needle)
                || str_contains((string) $pasien->nik, $search));

        $page = max(1, (int) Paginator::resolveCurrentPage());
        $offset = ($page - 1) * $perPage;

        $semarError = null;
        $scope = $this->semarScopeFilters($request->user());
        $pageRows = collect();
        $total = 0;

        if (! $scope['enabled']) {
            $sorted = $localSearch->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();
            $total = $sorted->count();
            $pageRows = $sorted->forPage($page, $perPage)->values();
        } else {
            try {
                $semarFilters = $scope['filters'];
                if ($search !== '') {
                    $semarFilters['search'] = $search;
                }

                // Pasien lokal yang juga muncul di daftar Semar (dengan filter
                // yang sama) ditampilkan dari baris Semar + data lokal; sisanya
                // adalah baris lokal murni yang ditambahkan ke daftar.
                $localNiks = $localSearch
                    ->pluck('nik')
                    ->filter(fn ($nik) => preg_match('/^\d{16}$/', (string) $nik) === 1)
                    ->map(fn ($nik) => (string) $nik)
                    ->unique()
                    ->values()
                    ->all();
                $matchedByNik = $localNiks === []
                    ? collect()
                    : $semarBetul->matchNiks($tahun, $localNiks, $semarFilters);

                $localOnly = $localSearch->filter(function (Pasien $pasien) use ($matchedByNik) {
                    $nik = (string) $pasien->nik;

                    return preg_match('/^\d{16}$/', $nik) !== 1 || ! $matchedByNik->has($nik);
                })->values();

                $localOnlyCount = $localOnly->count();
                // Ambil hanya jendela baris Semar yang bisa masuk halaman ini.
                $windowStart = max(0, $offset - $localOnlyCount);
                $windowEnd = $offset + $perPage;

                $semarResult = $semarBetul->range($tahun, $semarFilters, $windowStart, $windowEnd);
                $total = $semarResult['total'] + $localOnlyCount;

                $candidates = collect();

                foreach ($semarResult['data'] as $pasienSemar) {
                    $nik = (string) ($pasienSemar['nik'] ?? '');
                    $local = $nik !== '' ? $localByNik->get($nik) : null;
                    $row = $this->pasienRow($pasienSemar, $local, $tahun);

                    $candidates->push([
                        'name' => (string) $row['name'],
                        'source' => 0,
                        'row' => $row,
                    ]);
                }

                foreach ($localOnly as $pasien) {
                    $row = $this->pasienRow(null, $pasien, $tahun);

                    $candidates->push([
                        'name' => (string) $row['name'],
                        'source' => 1,
                        'row' => $row,
                    ]);
                }

                $sorted = $candidates->sort(function (array $a, array $b) {
                    $cmp = strcasecmp($a['name'], $b['name']);

                    return $cmp !== 0 ? $cmp : ($a['source'] <=> $b['source']);
                })->values();

                $sliceStart = max(0, $offset - $windowStart);
                $pageRows = $sorted->slice($sliceStart, $perPage)->pluck('row')->values();
            } catch (RuntimeException $e) {
                // Daftar lokal tetap tampil walau bridging Semar Betul gagal.
                $semarError = 'Data Semar Betul tidak dapat diambil: '.$e->getMessage();
                $sorted = $localSearch->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();
                $total = $sorted->count();
                $pageRows = $sorted->forPage($page, $perPage)->values();
            }
        }

        $pasiens = new LengthAwarePaginator(
            $pageRows,
            $total,
            $perPage,
            $page,
            ['path' => route('pasiens.index'), 'query' => $request->query()],
        );

        $payload = [
            'pasiens' => $pasiens,
            'links' => $pasiens->linkCollection(),
            'filters' => [
                'search' => $search,
                'per_page' => $perPage,
                'tahun' => $tahun,
            ],
            'semarError' => $semarError,
        ];

        return view('pasiens.index', $payload);
    }

    /**
     * Satu baris daftar pasien: data Semar Betul bila ada, digabung dengan
     * data lokal bila pasiennya sudah tercatat di Rotan Semar.
     *
     * @param  array<string, mixed>|null  $pasienSemar
     */
    private function pasienRow(?array $pasienSemar, ?Pasien $pasien, int $tahun): array
    {
        return [
            'name' => $pasien?->name ?? (string) ($pasienSemar['name'] ?? '-'),
            'nik' => $pasien?->nik ?? (string) ($pasienSemar['nik'] ?? ''),
            'no_cm' => $pasienSemar['no_cm'] ?? null,
            'tb_03' => $pasienSemar['tb_03'] ?? null,
            'nik_complete' => $pasien !== null || (bool) ($pasienSemar['nik_complete'] ?? false),
            'date' => $this->formatDate(
                $pasien?->visit_date
                ?? $pasien?->treatment_start_date
                ?? ($pasienSemar['tgl_kunjungan'] ?? null)
            ),
            'treatment_start' => filled($pasien?->treatment_start_date)
                ? $this->formatDate($pasien->treatment_start_date)
                : null,
            'faskes' => $pasien?->faskes?->name ?? ($pasienSemar['faskes'] ?? '-'),
            'kelurahan' => $pasien?->kelurahan?->name ?? ($pasienSemar['kelurahan'] ?? '-'),
            'local' => $pasien,
            'semar' => $pasienSemar,
            'tahun' => $tahun,
        ];
    }

    private function formatDate(?string $value): string
    {
        if (blank($value)) {
            return '-';
        }

        try {
            return Carbon::parse($value)->format('d-m-Y');
        } catch (\Throwable) {
            return '-';
        }
    }

    public function create()
    {
        $payload = $this->pasienFormOptions();

        return view('pasiens.create', $payload);
    }

    /**
     * Form tambah pasien yang sudah terisi data dari Semar Betul.
     *
     * Dipakai tombol "Input Kebutuhan" pada daftar pasien untuk pasien Semar
     * yang belum ada di Rotan Semar. Setelah disimpan lewat pasiens.store,
     * pasien lokal beserta kebutuhannya terbentuk.
     */
    public function semarInput(Request $request, string $semarCode, SemarBetulService $semarBetul)
    {
        $tahun = (int) $request->input('tahun', now()->year);
        if ($tahun < 2020 || $tahun > now()->year + 1) {
            $tahun = now()->year;
        }

        try {
            $pasienSemar = $semarBetul->findPatient($tahun, $semarCode);
        } catch (RuntimeException $e) {
            return redirect()
                ->route('pasiens.index', ['tahun' => $tahun])
                ->with('error', 'Gagal mengambil data Semar Betul: '.$e->getMessage());
        }

        abort_if($pasienSemar === null, 404, 'Pasien Semar Betul tidak ditemukan.');
        abort_unless($this->canAccessSemarPatient($request->user(), $pasienSemar), 403);

        if (! ($pasienSemar['nik_complete'] ?? false)) {
            return redirect()
                ->route('pasiens.index', ['tahun' => $tahun])
                ->with('error', 'NIK pasien ini tidak lengkap di Semar Betul sehingga belum bisa ditambahkan otomatis.');
        }

        $local = Pasien::query()->where('nik', $pasienSemar['nik'])->first();

        if ($local) {
            if ($this->canAccessPasien($request->user(), $local)) {
                return redirect()
                    ->route('pasiens.edit', $local)
                    ->with('info', 'Pasien sudah ada di Rotan Semar. Lengkapi data dan kebutuhan di halaman ini.');
            }

            return redirect()
                ->route('pasiens.index', ['tahun' => $tahun])
                ->with('error', 'Pasien dengan NIK ini sudah terdaftar di Rotan Semar.');
        }

        $payload = array_merge([
            'pasien' => new Pasien($this->semarPrefill($pasienSemar)),
            'semarSource' => $pasienSemar,
            'semarYear' => $tahun,
            'showSemarButton' => false,
        ], $this->pasienFormOptions());

        return view('pasiens.create', $payload);
    }

    /**
     * Cari pasien pada bridging Semar Betul untuk mengisi form tambah pasien.
     *
     * Pencocokan memakai nama atau NIK (sebagian pun boleh), sama seperti
     * pencarian di aplikasi mobile. Hanya NIK lengkap 16 digit yang bisa
     * dipakai membuat pasien lokal karena kolom NIK bersifat unik dan wajib.
     */
    public function semarSearch(Request $request, SemarBetulService $semarBetul): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['required', 'string', 'min:3', 'max:100'],
            'tahun' => ['nullable', 'integer', 'between:2020,'.(now()->year + 1)],
        ]);

        $tahun = (int) ($validated['tahun'] ?? now()->year);
        $search = trim($validated['q']);

        try {
            $result = $semarBetul->paginate($tahun, ['search' => $search], 1, 20);
        } catch (RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengambil data Semar Betul: '.$e->getMessage(),
            ], 502);
        }

        $patients = $result['data'];

        $registeredNiks = Pasien::query()
            ->whereIn('nik', $patients->pluck('nik')->filter(
                fn ($nik) => preg_match('/^\d{16}$/', (string) $nik) === 1
            )->unique())
            ->pluck('nik')
            ->flip();

        return response()->json([
            'success' => true,
            'data' => $patients->map(fn (array $pasien) => [
                'name' => $pasien['name'],
                'nik' => $pasien['nik'],
                'no_cm' => $pasien['no_cm'] ?? null,
                'tb_03' => $pasien['tb_03'] ?? null,
                'nik_complete' => (bool) ($pasien['nik_complete'] ?? false),
                'already_registered' => $registeredNiks->has($pasien['nik']),
                'age' => $pasien['age'] ?? null,
                'gender' => $pasien['gender'] ?? null,
                'puskesmas' => $pasien['puskesmas'] ?? null,
                'faskes' => $pasien['faskes'] ?? null,
                'kecamatan' => $pasien['kecamatan'] ?? null,
                'kelurahan' => $pasien['kelurahan'] ?? null,
                'address' => $pasien['address'] ?? null,
                'pekerjaan' => $pasien['pekerjaan'] ?? null,
                'nama_kepala_keluarga' => $pasien['nama_kepala_keluarga'] ?? null,
                'pekerjaan_kepala_keluarga' => $pasien['pekerjaan_kepala_keluarga'] ?? null,
                'pola_asuh' => $pasien['pola_asuh'] ?? null,
                'status_pernikahan_orang_tua' => $pasien['status_pernikahan_orang_tua'] ?? null,
                'status_hamil' => $pasien['status_hamil'] ?? null,
                'perilaku_merokok' => $pasien['perilaku_merokok'] ?? null,
                'anggota_keluarga_merokok' => $pasien['anggota_keluarga_merokok'] ?? null,
                'kepemilikan_jkn' => $pasien['kepemilikan_jkn'] ?? null,
                'mendapatkan_bantuan' => $pasien['mendapatkan_bantuan'] ?? null,
            ])->values(),
        ]);
    }

    public function importPage(Request $request)
    {
        abort_unless($this->isAdminUser($request->user()), 403);

        $payload = [
            'importSummary' => session('import_summary'),
            'importErrors' => session('import_errors', []),
            'importFatal' => session('import_fatal'),
            // Hanya kolom wajib yang ditampilkan; daftar lengkap 59 kolom ada di
            // file template yang bisa diunduh dari halaman ini.
            'templateColumns' => array_map(
                fn (string $column) => $column === 'puskesmas_wilker' ? 'puskesmas wilker' : $column,
                PasienImport::REQUIRED_COLUMNS
            ),
        ];

        return view('pasiens.import', $payload);
    }

    public function importTemplate(Request $request)
    {
        abort_unless($this->isAdminUser($request->user()), 403);

        return Excel::download(new PasienImportTemplateExport, 'template-import-pasien.xlsx');
    }

    public function importStore(Request $request)
    {
        abort_unless($this->isAdminUser($request->user()), 403);

        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xls,csv', 'max:10240'],
        ]);

        $import = new PasienImport;
        Excel::import($import, $request->file('file'));

        $summary = $import->summary();

        // Kolom wajib tidak ada: seluruh file dibatalkan oleh importer. File
        // yang hanya berisi baris header tidak pernah sampai ke importer sama
        // sekali, jadi total 0 juga dianggap file kosong.
        $fatal = $import->fatalError()
            ?? ($summary['total'] === 0 ? 'File tidak berisi baris data. Isi template lalu unggah kembali.' : null);

        if ($fatal !== null) {
            return redirect()
                ->route('pasiens.import.index')
                ->with('import_fatal', $fatal);
        }

        return redirect()
            ->route('pasiens.import.index')
            ->with('import_summary', $summary)
            ->with('import_errors', $import->errors());
    }

    public function store(Request $request)
    {
        $validated = $this->validatePayload($request);
        $validated = $this->enforcePasienScopePayload($validated, $request);

        $kebutuhans = $validated['kebutuhans'];
        unset($validated['kebutuhans']);

        // Derive jenis_kebutuhan_ids from the kebutuhan rows
        $jenisKebutuhanIds = array_values(array_unique(array_column($kebutuhans, 'jenis_kebutuhan_id')));

        $pasien = Pasien::create($validated);
        $pasien->jenisKebutuhans()->sync($jenisKebutuhanIds);
        $this->syncKebutuhans($pasien, $kebutuhans);

        return redirect()->route('pasiens.index')->with('success', 'Pasien created successfully');
    }

    public function edit(Request $request, Pasien $pasien)
    {
        abort_if($request->user()->isKecamatan(), 403);
        abort_unless($this->canAccessPasien($request->user(), $pasien), 403);

        $pasien->load([
            'jenisKebutuhans:id,name',
            'kebutuhans:id,pasien_id,jenis_kebutuhan_id,opd_id,jenis_penanganan_id,need_detail,verification_status',
            'kebutuhans.jenisKebutuhan:id,name',
            'kebutuhans.opd:id,name',
            'kebutuhans.jenisPenanganan:id,name',
        ]);

        $payload = array_merge(['pasien' => $pasien], $this->pasienFormOptions());

        return view('pasiens.edit', $payload);
    }

    public function show(Request $request, Pasien $pasien)
    {
        abort_unless($this->canAccessPasien($request->user(), $pasien), 403);

        return $this->renderDetail($pasien);
    }

    /**
     * Halaman detail pasien.
     *
     * Dipakai juga dari detail Tindak Lanjut, karena user OPD tidak punya izin
     * pasiens.view dan tidak bisa membuka rute pasiens.show. Halaman asal bisa
     * dioper lewat $backUrl supaya tombol Kembali tidak menuju daftar pasien
     * yang tidak boleh dibuka user tersebut.
     */
    public function renderDetail(Pasien $pasien, ?string $backUrl = null)
    {
        $pasien->load([
            'faskes:id,name',
            'puskesmas:id,name',
            'kecamatan:id,name',
            'kelurahan:id,name',
            'pekerjaan:id,name',
            'familyHeadPekerjaan:id,name',
            'jenisKebutuhans:id,name',
            'kebutuhans:id,pasien_id,jenis_kebutuhan_id,opd_id,jenis_penanganan_id,need_detail,verification_status',
            'kebutuhans.jenisKebutuhan:id,name',
            'kebutuhans.opd:id,name',
            'kebutuhans.jenisPenanganan:id,name',
        ]);

        $payload = [
            'pasien' => $pasien,
            'renderValue' => fn ($value) => blank($value) ? '-' : $value,
            'renderBoolean' => fn ($value) => is_null($value) ? '-' : ($value ? 'Ya' : 'Tidak'),
            'backUrl' => $backUrl,
        ];

        return view('pasiens.show', $payload);
    }

    public function update(Request $request, Pasien $pasien)
    {
        abort_if($request->user()->isKecamatan(), 403);
        abort_unless($this->canAccessPasien($request->user(), $pasien), 403);

        $validated = $this->validatePayload($request, $pasien);
        $validated = $this->enforcePasienScopePayload($validated, $request);

        $kebutuhans = $validated['kebutuhans'];
        unset($validated['kebutuhans']);

        // Derive jenis_kebutuhan_ids from the kebutuhan rows
        $jenisKebutuhanIds = array_values(array_unique(array_column($kebutuhans, 'jenis_kebutuhan_id')));

        $pasien->update($validated);
        $pasien->jenisKebutuhans()->sync($jenisKebutuhanIds);
        $this->syncKebutuhans($pasien, $kebutuhans);

        return redirect()->route('pasiens.index')->with('success', 'Pasien updated successfully');
    }

    public function destroy(Request $request, Pasien $pasien)
    {
        abort_if($request->user()->isKecamatan(), 403);
        abort_unless($this->canAccessPasien($request->user(), $pasien), 403);

        $pasien->delete();

        return redirect()->route('pasiens.index')->with('success', 'Pasien deleted successfully');
    }

    private function validatePayload(Request $request, ?Pasien $pasien = null): array
    {
        $payload = $this->normalizePayload($request->all());

        return Validator::make($payload, [
            // Data Diri
            'name' => ['required', 'string', 'max:255'],
            'nik' => [
                'required',
                'digits:16',
                Rule::unique('pasiens', 'nik')->ignore($pasien?->id),
            ],
            'birth_date' => ['required', 'date'],
            'gender' => ['required', Rule::in(['laki-laki', 'perempuan'])],
            'faskes_id' => ['required', 'exists:faskes,id'],
            'puskesmas_id' => ['required', 'exists:puskesmas,id'],
            'kecamatan_id' => ['required', 'exists:kecamatans,id'],
            'kelurahan_id' => ['required', 'exists:kelurahans,id'],
            'address' => ['required', 'string'],
            'coordinates' => ['nullable', 'string', 'max:255'],
            'new_address' => ['nullable', 'string'],
            'weight' => ['nullable', 'integer', 'min:0'],
            'height' => ['nullable', 'integer', 'min:0'],
            'ever_received_assistance' => ['required', 'boolean'],
            'willing_to_help' => ['required', 'boolean'],

            // Pekerjaan
            'economic_status' => ['nullable', Rule::in(['miskin', 'sederhana', 'mampu'])],
            'pekerjaan_id' => ['nullable', 'exists:pekerjaan,id'],
            'workplace_name' => ['nullable', 'string', 'max:255'],
            'workplace_address' => ['nullable', 'string', 'max:255'],

            // Keluarga
            'family_head_name' => ['nullable', 'string', 'max:255'],
            'family_head_nik' => ['nullable', 'digits:16'],
            'family_head_pekerjaan_id' => ['nullable', 'exists:pekerjaan,id'],
            'parent_marital_status' => ['nullable', Rule::in(['menikah', 'cerai'])],
            'parenting_pattern' => ['nullable', 'string', 'max:255'],
            'family_income_range' => ['nullable', Rule::in(['<1000000', '>1000000'])],
            'respondent' => ['required', 'boolean'],
            'patient_relationship' => ['nullable', Rule::in(['pasien-sendiri', 'orang-tua', 'anak'])],

            // Riwayat Kesehatan
            'tb_so_ro' => ['nullable', 'integer', 'min:0'],
            'treatment_start_date' => ['nullable', 'date'],
            'visit_date' => ['nullable', 'date'],
            'information_date' => ['nullable', 'date'],
            'treatment_status' => ['nullable', Rule::in(['terlaksana', 'belum'])],
            'transmission_source' => ['nullable', 'string', 'max:255'],
            'follow_up_plan' => ['nullable', 'string'],
            'pregnancy_status' => ['required', 'boolean'],
            'comorbid_status' => ['required', 'boolean'],
            'smoking_behavior' => ['required', 'boolean'],
            'family_smoking_status' => ['required', 'boolean'],
            'immunization_status' => ['nullable', Rule::in(['lengkap', 'tidak-lengkap'])],
            'nutritional_status' => ['nullable', Rule::in(['normal', 'tidak-normal'])],
            'jkn_ownership' => ['required', 'boolean'],

            // Kondisi Rumah
            'home_area' => ['nullable', 'string', 'max:255'],
            'house_area' => ['nullable', 'string', 'max:255'],
            'house_type' => ['nullable', 'string', 'max:255'],
            'house_status' => ['nullable', 'string', 'max:255'],
            'home_lighting' => ['nullable', 'string', 'max:255'],
            'home_humidity' => ['nullable', 'string', 'max:255'],
            'home_cleanliness' => ['nullable', 'string', 'max:255'],
            'home_floor' => ['nullable', 'string', 'max:255'],
            'home_ventilation' => ['nullable', 'string', 'max:255'],
            'home_ceiling' => ['nullable', 'string', 'max:255'],
            'home_ceiling_condition' => ['nullable', 'string', 'max:255'],
            'home_wall' => ['nullable', 'string', 'max:255'],
            'home_bedroom_window' => ['nullable', 'string', 'max:255'],
            'home_family_room_window' => ['nullable', 'string', 'max:255'],
            'home_kitchen_smoke_hole' => ['nullable', 'string', 'max:255'],
            'home_open_family_room_window' => ['nullable', 'string', 'max:255'],
            'home_clean_house_habit' => ['nullable', 'string', 'max:255'],

            // Kondisi Sanitasi
            'sanitation_clean_water' => ['nullable', 'string', 'max:255'],
            'sanitation_toilet' => ['nullable', 'string', 'max:255'],
            'sanitation_wastewater_disposal' => ['nullable', 'string', 'max:255'],
            'sanitation_garbage_water_disposal' => ['nullable', 'string', 'max:255'],
            'sanitation_trash' => ['nullable', 'string', 'max:255'],
            'sanitation_feces_disposal' => ['nullable', 'string', 'max:255'],
            'sanitation_throw_trash_habit' => ['nullable', 'string', 'max:255'],
            'sanitation_handwashing_habit' => ['nullable', 'string', 'max:255'],

            // Kondisi Hewan
            'has_livestock' => ['nullable', 'boolean'],
            'has_animal_cage' => ['nullable', 'boolean'],

            // Catatan & Kebutuhan
            'catatan_kebutuhan' => ['nullable', 'string'],
            'kebutuhans' => ['required', 'array', 'min:1'],
            'kebutuhans.*.jenis_kebutuhan_id' => ['required', 'exists:jenis_kebutuhans,id'],
            'kebutuhans.*.opd_id' => ['required', 'exists:opds,id'],
            'kebutuhans.*.jenis_penanganan_id' => ['required', 'exists:jenis_penanganans,id'],
            'kebutuhans.*.need_detail' => ['required', 'string'],
        ], $this->validationMessages(), $this->validationAttributes())->after(function ($validator) use ($payload) {
            $kebutuhansPayload = $payload['kebutuhans'] ?? [];
            $jkIds = array_values(array_unique(array_filter(array_column($kebutuhansPayload, 'jenis_kebutuhan_id'))));

            $allowedMap = JenisKebutuhan::query()
                ->with('jenisPenanganans:id')
                ->whereIn('id', $jkIds)
                ->get()
                ->mapWithKeys(fn ($jk) => [$jk->id => $jk->jenisPenanganans->pluck('id')->all()])
                ->toArray();

            foreach ($kebutuhansPayload as $index => $item) {
                $jkId = (int) ($item['jenis_kebutuhan_id'] ?? 0);
                $jpId = (int) ($item['jenis_penanganan_id'] ?? 0);

                if (! $jkId || ! $jpId) {
                    continue;
                }

                $allowed = $allowedMap[$jkId] ?? [];
                if (! in_array($jpId, $allowed, true)) {
                    $validator->errors()->add("kebutuhans.$index.jenis_penanganan_id", 'Jenis penanganan tidak sesuai dengan jenis kebutuhan.');
                }
            }
        })->validate();
    }

    /**
     * Pesan validasi berbahasa Indonesia untuk form pasien. Kuncinya mengikuti
     * nama rule yang dipakai di validatePayload(), sedangkan placeholder
     * :attribute diisi dari validationAttributes() di bawah.
     */
    private function validationMessages(): array
    {
        return [
            'required' => ':attribute wajib diisi.',
            'string' => ':attribute harus berupa teks.',
            'integer' => ':attribute harus berupa angka bulat.',
            'date' => ':attribute harus berupa tanggal yang valid.',
            'boolean' => ':attribute wajib dipilih.',
            'digits' => ':attribute harus terdiri dari :digits digit angka.',
            'array' => ':attribute harus berupa daftar.',
            'exists' => ':attribute yang dipilih tidak valid.',
            'in' => ':attribute yang dipilih tidak valid.',
            'unique' => ':attribute sudah terdaftar.',

            // Rule ukuran punya pesan berbeda per tipe data. Laravel memilih
            // sendiri salah satu kunci di bawah sesuai isi field.
            'max' => [
                'string' => ':attribute tidak boleh lebih dari :max karakter.',
                'array' => ':attribute tidak boleh lebih dari :max item.',
                'numeric' => ':attribute tidak boleh lebih dari :max.',
            ],
            'min' => [
                'string' => ':attribute minimal :min karakter.',
                'array' => ':attribute minimal berisi :min item.',
                'numeric' => ':attribute tidak boleh kurang dari :min.',
            ],
        ];
    }

    /**
     * Nama field pada pesan error diambil dari label yang tampil di atas tiap
     * input pada resources/views/pasiens/_form.blade.php, supaya pengguna membaca
     * "NIK wajib diisi." alih-alih "The nik field is required."
     */
    private function validationAttributes(): array
    {
        return [
            // Data diri
            'name' => 'Nama Pasien',
            'nik' => 'NIK',
            'birth_date' => 'Tanggal Lahir',
            'gender' => 'Jenis Kelamin',
            'faskes_id' => 'Faskes',
            'puskesmas_id' => 'Puskesmas',
            'kecamatan_id' => 'Kecamatan',
            'kelurahan_id' => 'Kelurahan',
            'address' => 'Alamat KTP',
            'new_address' => 'Alamat Domisili',
            'coordinates' => 'Koordinat',
            'weight' => 'Berat Badan',
            'height' => 'Tinggi Badan',
            'ever_received_assistance' => 'Pernah Mendapatkan Bantuan',
            'willing_to_help' => 'Bersedia Dibantu',

            // Pekerjaan
            'economic_status' => 'Status Ekonomi',
            'pekerjaan_id' => 'Pekerjaan',
            'workplace_name' => 'Nama Tempat Bekerja',
            'workplace_address' => 'Alamat Tempat Bekerja',

            // Keluarga
            'family_head_name' => 'Nama Kepala Keluarga',
            'family_head_nik' => 'NIK Kepala Keluarga',
            'family_head_pekerjaan_id' => 'Pekerjaan Kepala Keluarga',
            'parent_marital_status' => 'Status Perkawinan Orang Tua',
            'parenting_pattern' => 'Pola Asuh',
            'family_income_range' => 'Rentang Pendapatan',
            'respondent' => 'Responden',
            'patient_relationship' => 'Hubungan dengan Pasien',

            // Riwayat kesehatan
            'tb_so_ro' => 'TB SO/RO',
            'treatment_start_date' => 'Tanggal Mulai Pengobatan',
            'visit_date' => 'Tanggal Kunjungan',
            'information_date' => 'Tanggal Informasi',
            'treatment_status' => 'Status Pengobatan',
            'transmission_source' => 'Sumber Penularan',
            'follow_up_plan' => 'Rencana Tindak Lanjut',
            'pregnancy_status' => 'Status Kehamilan',
            'comorbid_status' => 'Status Komorbid',
            'smoking_behavior' => 'Perilaku Merokok',
            'family_smoking_status' => 'Keluarga Merokok',
            'immunization_status' => 'Status Imunisasi',
            'nutritional_status' => 'Status Gizi',
            'jkn_ownership' => 'Kepemilikan JKN',

            // Kondisi rumah, labelnya berasal dari daftar di _form.blade.php:348-364
            'home_area' => 'Area Rumah',
            'house_area' => 'Luas Rumah',
            'house_type' => 'Tipe Rumah',
            'house_status' => 'Status Rumah',
            'home_lighting' => 'Pencahayaan',
            'home_humidity' => 'Kelembapan',
            'home_cleanliness' => 'Kebersihan Rumah',
            'home_floor' => 'Lantai',
            'home_ventilation' => 'Ventilasi',
            'home_ceiling' => 'Plafon',
            'home_ceiling_condition' => 'Kondisi Plafon',
            'home_wall' => 'Dinding',
            'home_bedroom_window' => 'Jendela Kamar',
            'home_family_room_window' => 'Jendela Ruang Keluarga',
            'home_kitchen_smoke_hole' => 'Lubang Asap Dapur',
            'home_open_family_room_window' => 'Jendela Ruang Keluarga Terbuka',
            'home_clean_house_habit' => 'Kebiasaan Membersihkan Rumah',

            // Kondisi sanitasi, labelnya berasal dari daftar di _form.blade.php:378-385
            'sanitation_clean_water' => 'Air Bersih',
            'sanitation_toilet' => 'Toilet',
            'sanitation_wastewater_disposal' => 'Pembuangan Air Limbah',
            'sanitation_garbage_water_disposal' => 'Pembuangan Sampah',
            'sanitation_trash' => 'Tempat Sampah',
            'sanitation_feces_disposal' => 'Pembuangan Feses',
            'sanitation_throw_trash_habit' => 'Kebiasaan Membuang Sampah',
            'sanitation_handwashing_habit' => 'Kebiasaan Cuci Tangan',

            // Kondisi hewan
            'has_livestock' => 'Punya Ternak',
            'has_animal_cage' => 'Punya Kandang Hewan',

            // Catatan & kebutuhan. Tanda * dipakai Laravel untuk mencocokkan
            // indeks baris, mis. kebutuhans.0.jenis_kebutuhan_id.
            'catatan_kebutuhan' => 'Catatan Kebutuhan',
            'kebutuhans' => 'Daftar kebutuhan',
            'kebutuhans.*.jenis_kebutuhan_id' => 'Jenis Kebutuhan',
            'kebutuhans.*.opd_id' => 'OPD',
            'kebutuhans.*.jenis_penanganan_id' => 'Jenis Penanganan',
            'kebutuhans.*.need_detail' => 'Detail Kebutuhan',
        ];
    }

    private function normalizePayload(array $payload): array
    {
        $nullableFields = [
            'coordinates',
            'new_address',
            'weight',
            'height',
            'economic_status',
            'pekerjaan_id',
            'workplace_name',
            'workplace_address',
            'family_head_name',
            'family_head_nik',
            'family_head_pekerjaan_id',
            'parent_marital_status',
            'parenting_pattern',
            'family_income_range',
            'patient_relationship',
            'tb_so_ro',
            'treatment_start_date',
            'visit_date',
            'information_date',
            'treatment_status',
            'transmission_source',
            'follow_up_plan',
            'immunization_status',
            'nutritional_status',
            'home_area',
            'house_area',
            'house_type',
            'house_status',
            'home_lighting',
            'home_humidity',
            'home_cleanliness',
            'home_floor',
            'home_ventilation',
            'home_ceiling',
            'home_ceiling_condition',
            'home_wall',
            'home_bedroom_window',
            'home_family_room_window',
            'home_kitchen_smoke_hole',
            'home_open_family_room_window',
            'home_clean_house_habit',
            'sanitation_clean_water',
            'sanitation_toilet',
            'sanitation_wastewater_disposal',
            'sanitation_garbage_water_disposal',
            'sanitation_trash',
            'sanitation_feces_disposal',
            'sanitation_throw_trash_habit',
            'sanitation_handwashing_habit',
            'has_livestock',
            'has_animal_cage',
            'catatan_kebutuhan',
        ];

        foreach ($nullableFields as $field) {
            if (array_key_exists($field, $payload) && $payload[$field] === '') {
                $payload[$field] = null;
            }
        }

        return $payload;
    }

    private function syncKebutuhans(Pasien $pasien, array $kebutuhans): void
    {
        $pasien->kebutuhans()->delete();

        $rows = array_map(function ($item) {
            return [
                'jenis_kebutuhan_id' => $item['jenis_kebutuhan_id'],
                'opd_id' => $item['opd_id'],
                'jenis_penanganan_id' => $item['jenis_penanganan_id'],
                'need_detail' => $item['need_detail'],
                'verification_status' => 'pending',
            ];
        }, $kebutuhans);

        $pasien->kebutuhans()->createMany($rows);
    }

    private function applyPasienScope($query, $user)
    {
        if (! $user) {
            return $query;
        }

        $roles = $user->getRoleNames()->map(fn ($name) => strtolower($name));

        if ($roles->contains('admin')) {
            return $query;
        }

        if ($roles->contains('puskesmas') && $user->puskesmas_id) {
            return $query->where('puskesmas_id', $user->puskesmas_id);
        }

        if ($roles->contains('kecamatan') && $user->kecamatan_id) {
            return $query->where('kecamatan_id', $user->kecamatan_id);
        }

        if ($roles->contains('kelurahan') && $user->kelurahan_id) {
            return $query->where('kelurahan_id', $user->kelurahan_id);
        }

        if ($roles->contains('opd') && $user->opd_id) {
            return $query->whereHas('kebutuhans', fn ($kq) => $kq->where('opd_id', $user->opd_id));
        }

        return $query->whereRaw('1 = 0');
    }

    private function canAccessPasien($user, Pasien $pasien): bool
    {
        if (! $user) {
            return false;
        }

        $roles = $user->getRoleNames()->map(fn ($name) => strtolower($name));

        if ($roles->contains('admin')) {
            return true;
        }

        if ($roles->contains('puskesmas')) {
            return (int) $user->puskesmas_id === (int) $pasien->puskesmas_id;
        }

        if ($roles->contains('kecamatan')) {
            return (int) $user->kecamatan_id === (int) $pasien->kecamatan_id;
        }

        if ($roles->contains('kelurahan')) {
            return (int) $user->kelurahan_id === (int) $pasien->kelurahan_id;
        }

        if ($roles->contains('opd') && $user->opd_id) {
            return $pasien->kebutuhans()->where('opd_id', $user->opd_id)->exists();
        }

        return false;
    }

    private function enforcePasienScopePayload(array $validated, Request $request): array
    {
        $user = $request->user();
        if (! $user) {
            return $validated;
        }

        $roles = $user->getRoleNames()->map(fn ($name) => strtolower($name));

        if ($roles->contains('puskesmas') && $user->puskesmas_id) {
            $validated['puskesmas_id'] = (int) $user->puskesmas_id;
        }

        if ($roles->contains('kecamatan') && $user->kecamatan_id) {
            $validated['kecamatan_id'] = (int) $user->kecamatan_id;
        }

        if ($roles->contains('kelurahan') && $user->kelurahan_id) {
            $validated['kelurahan_id'] = (int) $user->kelurahan_id;
        }

        return $validated;
    }

    private function pasienFormOptions(): array
    {
        return [
            'faskes' => Faskes::query()->orderBy('name')->get(['id', 'name']),
            'puskesmas' => Puskesmas::query()->orderBy('name')->get(['id', 'name']),
            'kecamatans' => Kecamatan::query()->orderBy('name')->get(['id', 'name']),
            'kelurahans' => Kelurahan::query()->orderBy('name')->get(['id', 'name', 'kecamatan_id']),
            'pekerjaan' => Pekerjaan::query()->orderBy('name')->get(['id', 'name']),
            'opds' => Opd::query()->orderBy('name')->get(['id', 'name']),
            'jenisPenanganans' => JenisPenanganan::query()->with(['opds:id,name', 'jenisKebutuhans:id,name'])->orderBy('name')->get(['id', 'name']),
            'jenisKebutuhans' => JenisKebutuhan::query()->with('jenisPenanganans:id,name')->orderBy('name')->get(['id', 'name']),
        ];
    }

    /**
     * Filter wilayah untuk API Semar Betul sesuai role user: admin bebas,
     * puskesmas/kecamatan/kelurahan hanya wilayahnya, role lain tidak mendapat
     * data Semar.
     *
     * @return array{enabled: bool, filters: array<string, string>}
     */
    private function semarScopeFilters($user): array
    {
        if (! $user) {
            return ['enabled' => false, 'filters' => []];
        }

        $roles = $user->getRoleNames()->map(fn ($name) => strtolower((string) $name));

        if ($roles->contains('admin')) {
            return ['enabled' => true, 'filters' => []];
        }

        if ($roles->contains('puskesmas') && $user->puskesmas_id) {
            $name = Puskesmas::query()->whereKey($user->puskesmas_id)->value('name');

            return filled($name)
                ? ['enabled' => true, 'filters' => ['puskesmas' => (string) $name]]
                : ['enabled' => false, 'filters' => []];
        }

        if ($roles->contains('kecamatan') && $user->kecamatan_id) {
            $name = Kecamatan::query()->whereKey($user->kecamatan_id)->value('name');

            return filled($name)
                ? ['enabled' => true, 'filters' => ['kecamatan' => (string) $name]]
                : ['enabled' => false, 'filters' => []];
        }

        if ($roles->contains('kelurahan') && $user->kelurahan_id) {
            $name = Kelurahan::query()->whereKey($user->kelurahan_id)->value('name');

            return filled($name)
                ? ['enabled' => true, 'filters' => ['kelurahan' => (string) $name]]
                : ['enabled' => false, 'filters' => []];
        }

        return ['enabled' => false, 'filters' => []];
    }

    /**
     * @param  array<string, mixed>  $patient
     */
    private function canAccessSemarPatient($user, array $patient): bool
    {
        if (! $user) {
            return false;
        }

        $roles = $user->getRoleNames()->map(fn ($name) => strtolower((string) $name));

        if ($roles->contains('admin')) {
            return true;
        }

        if ($roles->contains('puskesmas') && $user->puskesmas_id) {
            $name = Puskesmas::query()->whereKey($user->puskesmas_id)->value('name');

            return $this->normalizeMasterName($patient['puskesmas'] ?? null, true)
                === $this->normalizeMasterName($name, true);
        }

        if ($roles->contains('kecamatan') && $user->kecamatan_id) {
            $name = Kecamatan::query()->whereKey($user->kecamatan_id)->value('name');

            return $this->normalizeMasterName($patient['kecamatan'] ?? null)
                === $this->normalizeMasterName($name);
        }

        if ($roles->contains('kelurahan') && $user->kelurahan_id) {
            $name = Kelurahan::query()->whereKey($user->kelurahan_id)->value('name');

            return $this->normalizeMasterName($patient['kelurahan'] ?? null)
                === $this->normalizeMasterName($name);
        }

        return false;
    }

    /**
     * Petakan data Semar Betul ke kolom form pasien Rotan Semar.
     *
     * @param  array<string, mixed>  $patient
     * @return array<string, mixed>
     */
    private function semarPrefill(array $patient): array
    {
        $kecamatanId = $this->matchMasterId(Kecamatan::class, $patient['kecamatan'] ?? null);
        $kelurahanId = $this->matchMasterId(
            Kelurahan::class,
            $patient['kelurahan'] ?? null,
            false,
            $kecamatanId,
        );

        return [
            'name' => (string) ($patient['name'] ?? ''),
            'nik' => (string) ($patient['nik'] ?? ''),
            'gender' => $this->normalizeSemarGender($patient['gender'] ?? null),
            'faskes_id' => $this->matchMasterId(Faskes::class, $patient['faskes'] ?? null),
            'puskesmas_id' => $this->matchMasterId(Puskesmas::class, $patient['puskesmas'] ?? null, true),
            'kecamatan_id' => $kecamatanId,
            'kelurahan_id' => $kelurahanId,
            'address' => (string) ($patient['address'] ?? ''),
            'pekerjaan_id' => $this->matchMasterId(Pekerjaan::class, $patient['pekerjaan'] ?? null),
            'family_head_name' => (string) ($patient['nama_kepala_keluarga'] ?? ''),
            'family_head_pekerjaan_id' => $this->matchMasterId(Pekerjaan::class, $patient['pekerjaan_kepala_keluarga'] ?? null),
            'parenting_pattern' => (string) ($patient['pola_asuh'] ?? ''),
            'parent_marital_status' => $this->normalizeSemarMaritalStatus($patient['status_pernikahan_orang_tua'] ?? null),
            'pregnancy_status' => $this->semarYes($patient['status_hamil'] ?? null),
            'smoking_behavior' => $this->semarYes($patient['perilaku_merokok'] ?? null),
            'family_smoking_status' => $this->semarYes($patient['anggota_keluarga_merokok'] ?? null),
            'jkn_ownership' => $this->semarYes($patient['kepemilikan_jkn'] ?? null),
            'ever_received_assistance' => $this->semarYes($patient['mendapatkan_bantuan'] ?? null),
        ];
    }

    /**
     * Cocokkan nama master lokal dengan nama dari Semar Betul.
     *
     * @param  class-string  $model
     */
    private function matchMasterId(string $model, ?string $name, bool $ignorePuskesmasPrefix = false, ?int $kecamatanId = null): ?int
    {
        $needle = $this->normalizeMasterName($name, $ignorePuskesmasPrefix);

        if ($needle === '') {
            return null;
        }

        $query = $model::query()->select(['id', 'name']);

        if ($model === Kelurahan::class && $kecamatanId !== null) {
            $query->where('kecamatan_id', $kecamatanId);
        }

        foreach ($query->get() as $row) {
            if ($this->normalizeMasterName($row->name, $ignorePuskesmasPrefix) === $needle) {
                return $row->id;
            }
        }

        return null;
    }

    private function normalizeMasterName(?string $value, bool $ignorePuskesmasPrefix = false): string
    {
        $value = mb_strtolower(trim((string) $value));

        if ($ignorePuskesmasPrefix) {
            $value = preg_replace('/^puskesmas\s+/', '', $value) ?? $value;
        }

        return $value;
    }

    private function normalizeSemarGender(?string $value): string
    {
        $normalized = mb_strtolower(trim((string) $value));

        if (in_array($normalized, ['l', 'lk', 'laki-laki', 'laki laki', 'pria', 'male', 'm'], true)) {
            return 'laki-laki';
        }

        if (in_array($normalized, ['p', 'pr', 'perempuan', 'wanita', 'female', 'f'], true)) {
            return 'perempuan';
        }

        return '';
    }

    private function normalizeSemarMaritalStatus(?string $value): ?string
    {
        $normalized = mb_strtolower(trim((string) $value));

        if (str_contains($normalized, 'cerai')) {
            return 'cerai';
        }

        if (in_array($normalized, ['kawin', 'menikah', 'married'], true)) {
            return 'menikah';
        }

        return null;
    }

    private function semarYes(?string $value): bool
    {
        return in_array(mb_strtolower(trim((string) $value)), ['ya', 'yes', '1', 'true'], true);
    }

    private function isAdminUser($user): bool
    {
        if (! $user) {
            return false;
        }

        return $user->getRoleNames()
            ->map(fn ($name) => strtolower((string) $name))
            ->contains('admin');
    }
}
