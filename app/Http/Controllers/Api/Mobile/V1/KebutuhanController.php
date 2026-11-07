<?php

namespace App\Http\Controllers\Api\Mobile\V1;

use App\Http\Controllers\Controller;
use App\Models\PasienKebutuhan;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class KebutuhanController extends Controller
{
    /**
     * Daftar kebutuhan pasien yang bisa ditindaklanjuti, mengikuti scope
     * halaman Tindak Lanjut web (admin, OPD, puskesmas, kecamatan, kelurahan).
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = in_array((int) $request->input('per_page', 10), [10, 25, 50], true)
            ? (int) $request->input('per_page', 10)
            : 10;

        $query = $this->applyScope(PasienKebutuhan::query(), $request->user())
            ->with([
                'pasien:id,name,nik',
                'opd:id,name',
                'jenisPenanganan:id,name',
                'jenisKebutuhan:id,name',
            ])
            ->withCount('tindakLanjuts')
            ->when($request->filled('status'), function ($builder) use ($request) {
                $builder->where('verification_status', (string) $request->input('status'));
            })
            ->when($request->filled('search'), function ($builder) use ($request) {
                $search = (string) $request->input('search');
                $builder->whereHas('pasien', function ($pasien) use ($search) {
                    $pasien->where('name', 'like', "%{$search}%")
                        ->orWhere('nik', 'like', "%{$search}%");
                });
            })
            ->latest()
            ->paginate($perPage)
            ->through(fn (PasienKebutuhan $item) => $this->transformListItem($item));

        return response()->json(ApiResponse::paginated('Daftar tindak lanjut penanganan.', $query));
    }

    public function show(Request $request, PasienKebutuhan $pasienKebutuhan): JsonResponse
    {
        if (!$this->canAccessTindakLanjut($request->user(), $pasienKebutuhan)) {
            return response()->json(ApiResponse::error('Anda tidak memiliki akses data kebutuhan ini.', [], 403), 403);
        }

        $pasienKebutuhan->load([
            'pasien:id,name,nik,address,catatan_kebutuhan',
            'opd:id,name',
            'jenisPenanganan:id,name',
            'jenisKebutuhan:id,name',
            'tindakLanjuts' => fn ($q) => $q->with(['user:id,name,email', 'fotos:id,tindak_lanjut_id,path']),
        ]);

        return response()->json(ApiResponse::success('Detail kebutuhan pasien.', [
            'id' => $pasienKebutuhan->id,
            'verification_status' => $pasienKebutuhan->verification_status,
            'verification_status_label' => PasienKebutuhan::STATUS_LABELS[$pasienKebutuhan->verification_status] ?? $pasienKebutuhan->verification_status,
            'is_terminal' => in_array($pasienKebutuhan->verification_status, ['tidak_layak', 'selesai'], true),
            // Aturan ini mengikuti halaman web Tindak Lanjut: hanya pemilik izin
            // tindak-lanjut.riwayat.create yang boleh menambah riwayat (selama
            // status belum final), dan hanya pemilik izin tindak-lanjut.selesai
            // yang boleh menyelesaikan penanganan.
            'can_create_follow_up' => $this->canCreateFollowUp($request->user(), $pasienKebutuhan),
            'can_mark_done' => $this->canMarkDone($request->user(), $pasienKebutuhan),
            'tindak_lanjut_count' => $pasienKebutuhan->tindakLanjuts->count(),
            'need_detail' => $pasienKebutuhan->need_detail,
            'pasien' => [
                'id' => $pasienKebutuhan->pasien?->id,
                'name' => $pasienKebutuhan->pasien?->name,
                'nik' => $pasienKebutuhan->pasien?->nik,
                'address' => $pasienKebutuhan->pasien?->address,
                'catatan_kebutuhan' => $pasienKebutuhan->pasien?->catatan_kebutuhan,
            ],
            'jenis_kebutuhan' => $pasienKebutuhan->jenisKebutuhan?->name,
            'jenis_penanganan' => $pasienKebutuhan->jenisPenanganan?->name,
            'opd' => $pasienKebutuhan->opd?->name,
            'tindak_lanjuts' => $pasienKebutuhan->tindakLanjuts->map(function ($item) {
                return [
                    'id' => $item->id,
                    'keterangan' => $item->keterangan,
                    'status' => $item->status,
                    'status_label' => $item->status ? (PasienKebutuhan::STATUS_LABELS[$item->status] ?? $item->status) : null,
                    'created_at' => optional($item->created_at)?->toISOString(),
                    'user' => [
                        'id' => $item->user?->id,
                        'name' => $item->user?->name,
                        'email' => $item->user?->email,
                    ],
                    'fotos' => $item->fotos->map(function ($foto) {
                        return [
                            'id' => $foto->id,
                            'path' => $foto->path,
                            'url' => $foto->url,
                        ];
                    })->values(),
                ];
            })->values(),
        ]));
    }

    public function verify(Request $request, PasienKebutuhan $pasienKebutuhan): JsonResponse
    {
        if (!$this->canAccessTindakLanjut($request->user(), $pasienKebutuhan)) {
            return response()->json(ApiResponse::error('Anda tidak memiliki akses data kebutuhan ini.', [], 403), 403);
        }

        if (!$request->user()?->can('tindak-lanjut.verifikasi')) {
            return response()->json(ApiResponse::error('Anda tidak memiliki izin verifikasi tindak lanjut.', [], 403), 403);
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in(['proses', 'pending_bantuan', 'tidak_layak'])],
        ]);

        $pasienKebutuhan->update(['verification_status' => $validated['status']]);

        return response()->json(ApiResponse::success('Status verifikasi berhasil diperbarui.', [
            'id' => $pasienKebutuhan->id,
            'verification_status' => $pasienKebutuhan->verification_status,
        ]));
    }

    public function addFollowUp(Request $request, PasienKebutuhan $pasienKebutuhan): JsonResponse
    {
        if (!$this->canAccessTindakLanjut($request->user(), $pasienKebutuhan)) {
            return response()->json(ApiResponse::error('Anda tidak memiliki akses data kebutuhan ini.', [], 403), 403);
        }

        if (!$request->user()?->can('tindak-lanjut.riwayat.create')) {
            return response()->json(ApiResponse::error('Anda tidak memiliki izin menambah tindak lanjut.', [], 403), 403);
        }

        // Samakan dengan halaman web: tindak lanjut masih bisa ditambah selama
        // status belum final (tidak_layak / selesai).
        if (in_array($pasienKebutuhan->verification_status, ['tidak_layak', 'selesai'], true)) {
            return response()->json(ApiResponse::error('Tidak dapat menambahkan tindak lanjut pada status ini.', [], 422), 422);
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(['proses', 'pending_bantuan', 'tidak_layak', 'selesai'])],
            'keterangan' => ['required', 'string', 'max:2000'],
            'fotos' => ['required', 'array', 'min:1'],
            'fotos.*' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ], [
            'fotos.required' => 'Minimal 1 foto wajib diunggah.',
            'fotos.min' => 'Minimal 1 foto wajib diunggah.',
            'fotos.*.image' => 'File harus berupa gambar.',
            'fotos.*.mimes' => 'Format foto harus JPG, PNG, atau WebP.',
            'fotos.*.max' => 'Ukuran foto maksimal 5MB.',
        ]);

        $created = DB::transaction(function () use ($request, $pasienKebutuhan, $validated) {
            $tindakLanjut = $pasienKebutuhan->tindakLanjuts()->create([
                'keterangan' => $validated['keterangan'],
                'status' => $validated['status'] ?? null,
                'user_id' => $request->user()->id,
            ]);

            foreach ($request->file('fotos') as $foto) {
                $path = $foto->store('tindak-lanjut/' . $tindakLanjut->id, 'public');
                $tindakLanjut->fotos()->create(['path' => $path]);
            }

            if (!empty($validated['status'])) {
                $pasienKebutuhan->update(['verification_status' => $validated['status']]);
            }

            return $tindakLanjut->load(['user:id,name,email', 'fotos:id,tindak_lanjut_id,path']);
        });

        return response()->json(ApiResponse::success('Tindak lanjut berhasil ditambahkan.', [
            'id' => $created->id,
            'keterangan' => $created->keterangan,
            'status' => $created->status,
            'verification_status' => $pasienKebutuhan->fresh()->verification_status,
            'created_at' => optional($created->created_at)?->toISOString(),
            'user' => [
                'id' => $created->user?->id,
                'name' => $created->user?->name,
                'email' => $created->user?->email,
            ],
            'fotos' => $created->fotos->map(function ($foto) {
                return [
                    'id' => $foto->id,
                    'path' => $foto->path,
                    'url' => $foto->url,
                ];
            })->values(),
        ]));
    }

    public function markDone(Request $request, PasienKebutuhan $pasienKebutuhan): JsonResponse
    {
        if (!$this->canAccessTindakLanjut($request->user(), $pasienKebutuhan)) {
            return response()->json(ApiResponse::error('Anda tidak memiliki akses data kebutuhan ini.', [], 403), 403);
        }

        if (!$request->user()?->can('tindak-lanjut.selesai')) {
            return response()->json(ApiResponse::error('Anda tidak memiliki izin menyelesaikan penanganan.', [], 403), 403);
        }

        if (!in_array($pasienKebutuhan->verification_status, ['proses', 'pending_bantuan'], true)) {
            return response()->json(ApiResponse::error('Status tidak valid untuk diselesaikan.', [], 422), 422);
        }

        if ($pasienKebutuhan->tindakLanjuts()->count() === 0) {
            return response()->json(ApiResponse::error('Harus ada minimal satu riwayat tindak lanjut sebelum dapat diselesaikan.', [], 422), 422);
        }

        $pasienKebutuhan->update(['verification_status' => 'selesai']);

        return response()->json(ApiResponse::success('Penanganan telah diselesaikan.', [
            'id' => $pasienKebutuhan->id,
            'verification_status' => $pasienKebutuhan->verification_status,
        ]));
    }

    private function canCreateFollowUp($user, PasienKebutuhan $pasienKebutuhan): bool
    {
        // Admin punya semua permission, jadi cek permission cukup untuk
        // menyamakan perilaku dengan @can('tindak-lanjut.riwayat.create') di web.
        if (!$user || !$user->can('tindak-lanjut.riwayat.create')) {
            return false;
        }

        return !in_array($pasienKebutuhan->verification_status, ['tidak_layak', 'selesai'], true);
    }

    private function canMarkDone($user, PasienKebutuhan $pasienKebutuhan): bool
    {
        if (!$user || !$user->can('tindak-lanjut.selesai')) {
            return false;
        }

        return in_array($pasienKebutuhan->verification_status, ['proses', 'pending_bantuan'], true)
            && $pasienKebutuhan->tindakLanjuts->isNotEmpty();
    }

    private function transformListItem(PasienKebutuhan $item): array
    {
        return [
            'id' => $item->id,
            'verification_status' => $item->verification_status,
            'verification_status_label' => PasienKebutuhan::STATUS_LABELS[$item->verification_status] ?? $item->verification_status,
            'is_terminal' => in_array($item->verification_status, ['tidak_layak', 'selesai'], true),
            'need_detail' => $item->need_detail,
            'pasien' => [
                'id' => $item->pasien?->id,
                'name' => $item->pasien?->name,
                'nik' => $item->pasien?->nik,
            ],
            'jenis_kebutuhan' => $item->jenisKebutuhan?->name,
            'opd' => $item->opd?->name,
            'jenis_penanganan' => $item->jenisPenanganan?->name,
            'tindak_lanjut_count' => (int) ($item->tindak_lanjuts_count ?? 0),
            'created_at' => optional($item->created_at)?->toISOString(),
        ];
    }

    /**
     * Scope daftar kebutuhan mengikuti aturan halaman Tindak Lanjut web.
     */
    private function applyScope($query, $user)
    {
        if (!$user) {
            return $query->whereRaw('1 = 0');
        }

        $roles = $user->getRoleNames()->map(fn ($name) => strtolower($name));

        if ($roles->contains('admin')) {
            return $query;
        }

        if ($roles->contains('opd') && $user->opd_id) {
            return $query->where('opd_id', $user->opd_id);
        }

        if ($roles->contains('puskesmas') && $user->puskesmas_id) {
            return $query->whereHas('pasien', fn ($pasien) => $pasien->where('puskesmas_id', $user->puskesmas_id));
        }

        if ($roles->contains('kecamatan') && $user->kecamatan_id) {
            return $query->whereHas('pasien', fn ($pasien) => $pasien->where('kecamatan_id', $user->kecamatan_id));
        }

        if ($roles->contains('kelurahan') && $user->kelurahan_id) {
            return $query->whereHas('pasien', fn ($pasien) => $pasien->where('kelurahan_id', $user->kelurahan_id));
        }

        return $query->whereRaw('1 = 0');
    }

    private function canAccessTindakLanjut($user, PasienKebutuhan $pasienKebutuhan): bool
    {
        if (!$user) {
            return false;
        }

        $roles = $user->getRoleNames()->map(fn ($name) => strtolower($name));

        if ($roles->contains('admin')) {
            return true;
        }

        if ($roles->contains('opd')) {
            return (int) $user->opd_id === (int) $pasienKebutuhan->opd_id;
        }

        $pasienKebutuhan->loadMissing('pasien:id,puskesmas_id,kecamatan_id,kelurahan_id');

        if ($roles->contains('puskesmas')) {
            return (int) $user->puskesmas_id === (int) $pasienKebutuhan->pasien?->puskesmas_id;
        }

        if ($roles->contains('kecamatan')) {
            return (int) $user->kecamatan_id === (int) $pasienKebutuhan->pasien?->kecamatan_id;
        }

        if ($roles->contains('kelurahan')) {
            return (int) $user->kelurahan_id === (int) $pasienKebutuhan->pasien?->kelurahan_id;
        }

        return false;
    }
}
