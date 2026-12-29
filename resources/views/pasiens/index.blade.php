@php
    $title = 'Pasien';

    // Tombol disamakan dengan aturan di PasienController: permission menentukan
    // akses, dan role Kecamatan selalu hanya boleh melihat.
    $authUser = auth()->user();
    $canCreate = $authUser?->can('pasiens.create') ?? false;
    $canEdit = ($authUser?->can('pasiens.edit') ?? false) && ! $authUser?->isKecamatan();
    $canDelete = ($authUser?->can('pasiens.delete') ?? false) && ! $authUser?->isKecamatan();
@endphp
@extends('layouts.admin-blade')

@section('content')
    <div class="rounded-2xl border border-gray-200/70 bg-gray-50 shadow-sm">
        <div class="mx-auto max-w-7xl px-4 py-8 sm:px-6 lg:px-8">
            <div class="mb-8 flex items-start gap-4">
                <div class="flex h-12 w-12 items-center justify-center rounded-xl bg-cyan-50 text-cyan-600">
                    <i class="ti ti-users" style="font-size:1.5rem;" aria-hidden="true"></i>
                </div>
                <div>
                    <h1 class="text-3xl font-bold text-gray-900">Pasien</h1>
                </div>
            </div>

            @if (session('success'))
                <div class="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-700">{{ session('success') }}</div>
            @endif
            @if (session('error'))
                <div class="mb-4 rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-700">{{ session('error') }}</div>
            @endif
            @if (session('info'))
                <div class="mb-4 rounded-lg border border-cyan-200 bg-cyan-50 p-3 text-sm text-cyan-800">{{ session('info') }}</div>
            @endif
            @if ($semarError)
                <div class="mb-4 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800">{{ $semarError }}</div>
            @endif

            <div class="rounded-lg border border-gray-200 bg-white shadow-sm">
                <div class="border-b border-gray-200 p-6">
                    <form id="filter-form" method="GET" action="{{ route('pasiens.index') }}" class="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
                        <div class="relative flex-1 sm:max-w-xs">
                            <i class="ti ti-search pointer-events-none absolute top-1/2 left-3 -translate-y-1/2 text-gray-400" style="font-size:1rem;" aria-hidden="true"></i>
                            <input id="search" name="search" type="text" value="{{ $filters['search'] ?? '' }}" placeholder="Cari Nama / NIK Pasien" class="h-10 w-full rounded-md border border-gray-300 pl-10 pr-3 text-sm focus:border-cyan-500 focus:outline-none" />
                        </div>

                        <div class="flex flex-wrap items-center gap-2">
                            <label for="tahun" class="text-sm text-gray-600">Tahun Semar</label>
                            <select id="tahun" name="tahun" class="h-10 rounded-md border border-gray-300 px-3 text-sm focus:border-cyan-500 focus:outline-none">
                                @for ($year = now()->year; $year >= 2020; $year--)
                                    <option value="{{ $year }}" @selected(($filters['tahun'] ?? now()->year) == $year)>{{ $year }}</option>
                                @endfor
                            </select>
                            <label for="per_page" class="text-sm text-gray-600">Per halaman</label>
                            <select id="per_page" name="per_page" class="h-10 rounded-md border border-gray-300 px-3 text-sm focus:border-cyan-500 focus:outline-none">
                                @foreach ([10, 25, 50] as $size)
                                    <option value="{{ $size }}" @selected(($filters['per_page'] ?? 10) == $size)>{{ $size }}</option>
                                @endforeach
                            </select>
                            <button type="submit" class="inline-flex h-10 items-center rounded-md bg-cyan-600 px-4 text-sm font-medium text-white transition hover:bg-cyan-700">Cari</button>
                            @if (auth()->user()?->hasRole('Admin'))
                                <a href="{{ route('pasiens.import.index') }}" class="inline-flex h-10 items-center rounded-md border border-yellow-300 bg-yellow-50 px-4 text-sm font-medium text-yellow-700 transition hover:bg-yellow-100">Import Pasien</a>
                            @endif
                            @if ($canCreate)
                                <a href="{{ route('pasiens.create') }}" class="inline-flex h-10 items-center rounded-md bg-gray-900 px-4 text-sm font-medium text-white transition hover:bg-gray-800">Tambah Pasien</a>
                            @endif
                        </div>
                    </form>
                </div>

                <div class="px-4 pb-4">
                    <div class="overflow-x-auto rounded-md border border-gray-100">
                        <table class="min-w-full divide-y divide-gray-200 text-sm">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-4 py-3 text-left font-semibold text-gray-700">Identitas</th>
                                    <th class="px-4 py-3 text-left font-semibold text-gray-700">Tanggal Kunjungan</th>
                                    <th class="px-4 py-3 text-left font-semibold text-gray-700">Faskes</th>
                                    <th class="px-4 py-3 text-left font-semibold text-gray-700">Kelurahan</th>
                                    <th class="px-4 py-3 text-right font-semibold text-gray-700">Aksi</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 bg-white">
                                @forelse ($pasiens as $row)
                                    @php($local = $row['local'])
                                    <tr class="hover:bg-gray-50">
                                        <td class="px-4 py-3">
                                            <p class="font-medium text-gray-900">{{ $row['name'] }}</p>
                                            <p class="text-sm text-gray-500">{{ $row['nik'] ?: '-' }}</p>
                                            @if (filled($row['no_cm'] ?? null))
                                                <p class="text-xs font-semibold text-cyan-700">No. CM: {{ $row['no_cm'] }}</p>
                                            @endif
                                            @if (! $local)
                                                <span class="mt-1 inline-flex items-center gap-1 rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-[11px] font-medium text-amber-700">
                                                    <i class="ti ti-cloud-off" style="font-size:0.75rem;" aria-hidden="true"></i>
                                                    Belum Lengkap
                                                </span>
                                            @endif
                                        </td>
                                        <td class="px-4 py-3 text-gray-700">
                                            <p>{{ $row['date'] }}</p>
                                            @if ($row['treatment_start'])
                                                <p class="text-xs text-gray-500">Mulai pengobatan: {{ $row['treatment_start'] }}</p>
                                            @endif
                                        </td>
                                        <td class="px-4 py-3 text-gray-700">{{ $row['faskes'] ?: '-' }}</td>
                                        <td class="px-4 py-3 text-gray-700">{{ $row['kelurahan'] ?: '-' }}</td>
                                        <td class="px-4 py-3 text-right">
                                            <div class="flex justify-end gap-2">
                                                @if ($local)
                                                    <a href="{{ route('pasiens.show', $local->id) }}" class="inline-flex h-9 items-center rounded-md border border-gray-300 bg-white px-3 text-sm font-medium text-gray-700 transition hover:bg-gray-50">Detail</a>
                                                    @if ($canEdit)
                                                        <a href="{{ route('pasiens.edit', $local->id) }}" class="inline-flex h-9 items-center rounded-md border border-gray-300 bg-white px-3 text-sm font-medium text-gray-700 transition hover:bg-gray-50">Edit</a>
                                                    @endif
                                                    @if ($canDelete)
                                                        <form method="POST" action="{{ route('pasiens.destroy', $local->id) }}" data-confirm="Hapus pasien {{ $local->name }}? Data yang dihapus tidak dapat dikembalikan.">
                                                            @csrf
                                                            @method('DELETE')
                                                            <button type="submit" class="inline-flex h-9 items-center rounded-md border border-red-200 bg-white px-3 text-sm font-medium text-red-600 transition hover:bg-red-50">Hapus</button>
                                                        </form>
                                                    @endif
                                                @elseif (! $row['nik_complete'])
                                                    <span class="text-xs text-gray-400">NIK tidak lengkap di Semar Betul</span>
                                                @elseif (! filled($row['semar']['semar_pasien_code'] ?? null))
                                                    <span class="text-xs text-gray-400">Kode Semar tidak tersedia</span>
                                                @elseif ($canCreate)
                                                    <a
                                                        href="{{ route('pasiens.semar.input', ['semarCode' => $row['semar']['semar_pasien_code'], 'tahun' => $row['tahun']]) }}"
                                                        class="inline-flex h-9 items-center justify-center gap-2 whitespace-nowrap rounded-md bg-cyan-600 px-3 text-center text-sm font-medium text-white transition hover:bg-cyan-700"
                                                    >
                                                        <i class="ti ti-clipboard-plus" style="font-size:1rem;" aria-hidden="true"></i>
                                                        Input Kebutuhan
                                                    </a>
                                                @endif
                                            </div>
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="5" class="px-4 py-8 text-center text-gray-500">
                                            Tidak ada pasien pada tahun {{ $filters['tahun'] ?? now()->year }}.
                                            Coba ganti filter Tahun Semar untuk melihat pasien dari tahun lain.
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>

                @if ($links && $links->count() > 3)
                    <div class="mt-4 flex flex-col gap-3 border-t border-gray-200 px-4 py-4 sm:flex-row sm:items-center sm:justify-between">
                        <p class="text-sm text-gray-600">
                            Menampilkan <span class="font-medium">{{ $pasiens->firstItem() ?? 0 }}</span> -
                            <span class="font-medium">{{ $pasiens->lastItem() ?? 0 }}</span> dari
                            <span class="font-medium">{{ $pasiens->total() }}</span> data
                        </p>
                        <nav class="flex flex-wrap gap-1">
                            @foreach ($links as $link)
                                @if ($link['url'])
                                    <a href="{{ $link['url'] }}" class="rounded-md border px-3 py-1.5 text-sm transition-colors {{ $link['active'] ? 'border-cyan-500 bg-cyan-50 font-medium text-cyan-700' : 'border-gray-200 text-gray-600 hover:bg-gray-50' }}">{!! $link['label'] !!}</a>
                                @else
                                    <span class="rounded-md border border-gray-200 px-3 py-1.5 text-sm text-gray-400">{!! $link['label'] !!}</span>
                                @endif
                            @endforeach
                        </nav>
                    </div>
                @endif
            </div>
        </div>
    </div>
@endsection
