<?php

namespace App\Http\Controllers\Api\Mobile\V1;

use App\Http\Controllers\Controller;
use App\Models\KegiatanPenyuluhan;
use App\Models\Kecamatan;
use App\Models\Kelurahan;
use App\Support\ApiResponse;
use App\Support\MobileAccessScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class KegiatanPenyuluhanController extends Controller
{
    /**
     * Opsi dropdown mengikuti master Semar Betul.
     */
    private const JABATAN_OPTIONS = [
        'Promkes',
        'Sanitarian',
        'Epidemiolog',
        'Perawat',
        'Gasurkes P2P',
        'Gasurkes KIA',
        'Nutritionist',
        'Analis',
        'Bidan',
        'Dokter Umum',
        'Dokter Gigi',
        'Lainnya',
        'PP TBC',
        'PP HIV',
    ];

    private const MATERI_OPTIONS = [
        'TBC',
        'HIV',
        'Kusta',
        'Hepatitis',
        'DBD',
        'Diare',
        'Leptospirosis',
        'Rokok',
        'Gizi',
        'CTPS',
        'PHBS',
        'Napza',
        'Kesehatan Reproduksi',
        'Hipertensi',
        'Kesehatan Ibu dan Anak',
        'Covid-19',
        'Thalasemia',
        'Penyakit Menular Seksual (PMS)',
        'Tifoid',
        'Influenza Like Illness (ILI)',
        'Hand, Foot, Mouth Disease (HFMD)',
        'Frambusia',
        'Scabies',
        'ISPA-Pneumonia',
        'Wolbachia',
    ];

    private const MEDIA_PENYULUHAN_OPTIONS = [
        'Media Cetak',
        'Media Audio',
        'Media Audio Visual',
    ];

    private const SASARAN_OPTIONS = [
        'Bapak-bapak',
        'Ibu-ibu',
        'Anak Sekolah',
        'Bapak dan Ibu',
        'Mahasiswa',
        'Remaja',
        'Lansia',
        'Kader',
        'Ibu Hamil',
        'Pasien',
        'Keluarga Pasien',
        'Lintas Sektor',
        'Lainnya',
        'Guru / Pengajar',
    ];

    private const LINGKUP_OPTIONS = [
        'Dawis',
        'RT',
        'RW',
        'Posyandu',
        'Sekolah',
        'Kelurahan',
        'Kecamatan',
        'Puskesmas',
        'Lainnya',
        'Kelas Ibu Hamil',
        'Kelas Balita',
    ];

    public function index(Request $request): JsonResponse
    {
        $access = MobileAccessScope::accessMatrix($request->user());

        if (!$access['can_access_wilker']) {
            return response()->json(ApiResponse::error('Anda tidak memiliki akses domain WILKER.', [], 403), 403);
        }

        $perPage = in_array((int) $request->input('per_page', 10), [10, 25, 50], true)
            ? (int) $request->input('per_page', 10)
            : 10;

        $query = KegiatanPenyuluhan::query()
            ->with([
                'kecamatan:id,name',
                'kelurahan:id,name',
                'pasien:id,name,nik',
            ])
            ->when($request->filled('search'), function ($builder) use ($request) {
                $search = (string) $request->input('search');
                $builder->where(function ($inner) use ($search) {
                    $inner->where('nama_kegiatan', 'like', "%{$search}%")
                        ->orWhere('lokasi_kegiatan', 'like', "%{$search}%")
                        ->orWhere('sasaran', 'like', "%{$search}%")
                        ->orWhere('uraian_kegiatan', 'like', "%{$search}%");
                });
            })
            ->latest('tanggal_kegiatan')
            ->latest('id')
            ->paginate($perPage)
            ->through(fn (KegiatanPenyuluhan $item) => $this->transform($item));

        return response()->json(ApiResponse::paginated('Daftar kegiatan penyuluhan.', $query));
    }

    public function show(Request $request, KegiatanPenyuluhan $kegiatanPenyuluhan): JsonResponse
    {
        $access = MobileAccessScope::accessMatrix($request->user());

        if (!$access['can_access_wilker']) {
            return response()->json(ApiResponse::error('Anda tidak memiliki akses domain WILKER.', [], 403), 403);
        }

        $kegiatanPenyuluhan->loadMissing(['kecamatan:id,name', 'kelurahan:id,name', 'pasien:id,name,nik']);

        return response()->json(ApiResponse::success('Detail kegiatan penyuluhan.', $this->transform($kegiatanPenyuluhan)));
    }

    /**
     * Opsi dropdown form kegiatan penyuluhan (sumber Semar Betul).
     */
    public function options(Request $request): JsonResponse
    {
        $access = MobileAccessScope::accessMatrix($request->user());

        if (!$access['can_access_wilker']) {
            return response()->json(ApiResponse::error('Anda tidak memiliki akses domain WILKER.', [], 403), 403);
        }

        return response()->json(ApiResponse::success('Opsi form kegiatan penyuluhan.', [
            'jabatan' => self::JABATAN_OPTIONS,
            'materi' => self::MATERI_OPTIONS,
            'media_penyuluhan' => self::MEDIA_PENYULUHAN_OPTIONS,
            'sasaran' => self::SASARAN_OPTIONS,
            'lingkup' => self::LINGKUP_OPTIONS,
            'kecamatan' => Kecamatan::query()->select('id', 'name')->orderBy('name')->get(),
        ]));
    }

    /**
     * Daftar kelurahan pada kecamatan terpilih.
     */
    public function kelurahan(Request $request): JsonResponse
    {
        $access = MobileAccessScope::accessMatrix($request->user());

        if (!$access['can_access_wilker']) {
            return response()->json(ApiResponse::error('Anda tidak memiliki akses domain WILKER.', [], 403), 403);
        }

        $request->validate([
            'kecamatan_id' => 'required|exists:kecamatans,id',
        ]);

        $kelurahan = Kelurahan::query()
            ->where('kecamatan_id', (int) $request->input('kecamatan_id'))
            ->select('id', 'name')
            ->orderBy('name')
            ->get();

        return response()->json(ApiResponse::success('Daftar kelurahan.', $kelurahan));
    }

    /**
     * Daftar pasien indeks kasus, difilter berdasarkan kecamatan/kelurahan.
     */
    public function patients(Request $request): JsonResponse
    {
        $access = MobileAccessScope::accessMatrix($request->user());

        if (!$access['can_access_wilker']) {
            return response()->json(ApiResponse::error('Anda tidak memiliki akses domain WILKER.', [], 403), 403);
        }

        $request->validate([
            'kecamatan_id' => 'nullable|exists:kecamatans,id',
            'kelurahan_id' => 'nullable|exists:kelurahans,id',
            'search' => 'nullable|string|max:100',
        ]);

        $patients = MobileAccessScope::scopeWilkerPatients(MobileAccessScope::pasienBaseQuery(), $request->user())
            ->when($request->filled('kecamatan_id'), function ($query) use ($request) {
                $query->where('kecamatan_id', (int) $request->input('kecamatan_id'));
            })
            ->when($request->filled('kelurahan_id'), function ($query) use ($request) {
                $query->where('kelurahan_id', (int) $request->input('kelurahan_id'));
            })
            ->when($request->filled('search'), function ($query) use ($request) {
                $search = (string) $request->input('search');
                $query->where(function ($inner) use ($search) {
                    $inner->where('name', 'like', "%{$search}%")
                        ->orWhere('nik', 'like', "%{$search}%");
                });
            })
            ->orderBy('name')
            ->limit(100)
            ->get()
            ->map(fn ($pasien) => [
                'id' => $pasien->id,
                'name' => $pasien->name,
                'nik' => $pasien->nik,
            ]);

        return response()->json(ApiResponse::success('Daftar pasien indeks kasus.', $patients));
    }

    public function store(Request $request): JsonResponse
    {
        $access = MobileAccessScope::accessMatrix($request->user());

        if (!$access['can_access_wilker']) {
            return response()->json(ApiResponse::error('Anda tidak memiliki akses domain WILKER.', [], 403), 403);
        }

        $validated = $request->validate([
            'nama_kegiatan' => ['required', 'string', 'max:255'],
            'tanggal_kegiatan' => ['required', 'date'],
            'kecamatan_id' => ['nullable', 'exists:kecamatans,id'],
            'kelurahan_id' => ['nullable', 'exists:kelurahans,id'],
            'pasien_id' => ['nullable', 'exists:pasiens,id'],
            'jabatan' => ['nullable', Rule::in(self::JABATAN_OPTIONS)],
            'materi' => ['nullable', Rule::in(self::MATERI_OPTIONS)],
            'media_penyuluhan' => ['nullable', Rule::in(self::MEDIA_PENYULUHAN_OPTIONS)],
            'uraian_kegiatan' => ['required', 'string'],
            'lokasi_kegiatan' => ['required', 'string', 'max:255'],
            'koordinat_lokasi' => ['nullable', 'string', 'max:255'],
            'sasaran' => ['required', 'string', 'max:255'],
            'lingkup' => ['nullable', Rule::in(self::LINGKUP_OPTIONS)],
            'jumlah_sasaran' => ['required', 'integer', 'min:1'],
            'foto_kegiatan' => ['required', 'array', 'min:1'],
            'foto_kegiatan.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ], [
            'foto_kegiatan.required' => 'Minimal 1 foto wajib diunggah.',
            'foto_kegiatan.min' => 'Minimal 1 foto wajib diunggah.',
        ]);

        $created = DB::transaction(function () use ($request, $validated) {
            $storedPhotos = [];

            foreach ($request->file('foto_kegiatan', []) as $file) {
                $storedPhotos[] = $file->store('kegiatan-penyuluhan', 'public');
            }

            $koordinatLokasi = filled($validated['koordinat_lokasi'] ?? null) ? $validated['koordinat_lokasi'] : null;

            return KegiatanPenyuluhan::create([
                'kecamatan_id' => $validated['kecamatan_id'] ?? null,
                'kelurahan_id' => $validated['kelurahan_id'] ?? null,
                'pasien_id' => $validated['pasien_id'] ?? null,
                'nama_kegiatan' => $validated['nama_kegiatan'],
                'tanggal_kegiatan' => $validated['tanggal_kegiatan'],
                'jabatan' => $validated['jabatan'] ?? null,
                'materi' => $validated['materi'] ?? null,
                'media_penyuluhan' => $validated['media_penyuluhan'] ?? null,
                'uraian_kegiatan' => $validated['uraian_kegiatan'],
                'lokasi_kegiatan' => $validated['lokasi_kegiatan'],
                'koordinat_lokasi' => $koordinatLokasi,
                'sasaran' => $validated['sasaran'],
                'lingkup' => $validated['lingkup'] ?? null,
                'jumlah_sasaran' => $validated['jumlah_sasaran'],
                'foto_kegiatan' => $storedPhotos,
            ]);
        });

        return response()->json(ApiResponse::success('Kegiatan penyuluhan berhasil disimpan.', $this->transform($created)), 201);
    }

    public function update(Request $request, KegiatanPenyuluhan $kegiatanPenyuluhan): JsonResponse
    {
        $access = MobileAccessScope::accessMatrix($request->user());

        if (!$access['can_access_wilker']) {
            return response()->json(ApiResponse::error('Anda tidak memiliki akses domain WILKER.', [], 403), 403);
        }

        $validated = $request->validate([
            'nama_kegiatan' => ['required', 'string', 'max:255'],
            'tanggal_kegiatan' => ['required', 'date'],
            'kecamatan_id' => ['nullable', 'exists:kecamatans,id'],
            'kelurahan_id' => ['nullable', 'exists:kelurahans,id'],
            'pasien_id' => ['nullable', 'exists:pasiens,id'],
            'jabatan' => ['nullable', Rule::in(self::JABATAN_OPTIONS)],
            'materi' => ['nullable', Rule::in(self::MATERI_OPTIONS)],
            'media_penyuluhan' => ['nullable', Rule::in(self::MEDIA_PENYULUHAN_OPTIONS)],
            'uraian_kegiatan' => ['required', 'string'],
            'lokasi_kegiatan' => ['required', 'string', 'max:255'],
            'koordinat_lokasi' => ['nullable', 'string', 'max:255'],
            'sasaran' => ['required', 'string', 'max:255'],
            'lingkup' => ['nullable', Rule::in(self::LINGKUP_OPTIONS)],
            'jumlah_sasaran' => ['required', 'integer', 'min:1'],
            'existing_foto_kegiatan' => ['required', 'array', 'min:1'],
            'existing_foto_kegiatan.*' => ['string'],
            'foto_kegiatan' => ['nullable', 'array'],
            'foto_kegiatan.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ], [
            'existing_foto_kegiatan.required' => 'Minimal 1 foto harus dipertahankan.',
            'existing_foto_kegiatan.min' => 'Minimal 1 foto harus dipertahankan.',
        ]);

        $updated = DB::transaction(function () use ($request, $validated, $kegiatanPenyuluhan) {
            $existingPhotos = $validated['existing_foto_kegiatan'] ?? [];
            $originalPhotos = $kegiatanPenyuluhan->foto_kegiatan ?? [];
            $removedPhotos = array_values(array_diff($originalPhotos, $existingPhotos));
            $koordinatLokasi = filled($validated['koordinat_lokasi'] ?? null) ? $validated['koordinat_lokasi'] : null;

            foreach ($removedPhotos as $removedPhoto) {
                Storage::disk('public')->delete($removedPhoto);
            }

            $newPhotos = [];
            foreach ($request->file('foto_kegiatan', []) as $file) {
                $newPhotos[] = $file->store('kegiatan-penyuluhan', 'public');
            }

            $kegiatanPenyuluhan->update([
                'kecamatan_id' => $validated['kecamatan_id'] ?? null,
                'kelurahan_id' => $validated['kelurahan_id'] ?? null,
                'pasien_id' => $validated['pasien_id'] ?? null,
                'nama_kegiatan' => $validated['nama_kegiatan'],
                'tanggal_kegiatan' => $validated['tanggal_kegiatan'],
                'jabatan' => $validated['jabatan'] ?? null,
                'materi' => $validated['materi'] ?? null,
                'media_penyuluhan' => $validated['media_penyuluhan'] ?? null,
                'uraian_kegiatan' => $validated['uraian_kegiatan'],
                'lokasi_kegiatan' => $validated['lokasi_kegiatan'],
                'koordinat_lokasi' => $koordinatLokasi,
                'sasaran' => $validated['sasaran'],
                'lingkup' => $validated['lingkup'] ?? null,
                'jumlah_sasaran' => $validated['jumlah_sasaran'],
                'foto_kegiatan' => array_values(array_merge($existingPhotos, $newPhotos)),
            ]);

            return $kegiatanPenyuluhan->refresh();
        });

        return response()->json(ApiResponse::success('Kegiatan penyuluhan berhasil diperbarui.', $this->transform($updated)));
    }

    public function destroy(Request $request, KegiatanPenyuluhan $kegiatanPenyuluhan): JsonResponse
    {
        $access = MobileAccessScope::accessMatrix($request->user());

        if (!$access['can_access_wilker']) {
            return response()->json(ApiResponse::error('Anda tidak memiliki akses domain WILKER.', [], 403), 403);
        }

        foreach (($kegiatanPenyuluhan->foto_kegiatan ?? []) as $photoPath) {
            Storage::disk('public')->delete($photoPath);
        }

        $kegiatanPenyuluhan->delete();

        return response()->json(ApiResponse::success('Kegiatan penyuluhan berhasil dihapus.'));
    }

    private function transform(KegiatanPenyuluhan $item): array
    {
        $photos = collect($item->foto_kegiatan ?? [])
            ->map(fn (string $path) => Storage::disk('public')->url($path))
            ->values()
            ->all();

        return [
            'id' => $item->id,
            'kecamatan_id' => $item->kecamatan_id,
            'kecamatan_name' => $item->kecamatan?->name,
            'kelurahan_id' => $item->kelurahan_id,
            'kelurahan_name' => $item->kelurahan?->name,
            'pasien_id' => $item->pasien_id,
            'pasien_name' => $item->pasien?->name,
            'nama_kegiatan' => $item->nama_kegiatan,
            'tanggal_kegiatan' => $item->tanggal_kegiatan?->format('Y-m-d'),
            'jabatan' => $item->jabatan,
            'materi' => $item->materi,
            'media_penyuluhan' => $item->media_penyuluhan,
            'uraian_kegiatan' => $item->uraian_kegiatan,
            'lokasi_kegiatan' => $item->lokasi_kegiatan,
            'koordinat_lokasi' => $item->koordinat_lokasi,
            'sasaran' => $item->sasaran,
            'lingkup' => $item->lingkup,
            'jumlah_sasaran' => $item->jumlah_sasaran,
            'foto_kegiatan' => $photos,
            'created_at' => optional($item->created_at)?->toISOString(),
        ];
    }
}