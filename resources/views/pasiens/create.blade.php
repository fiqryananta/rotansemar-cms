@php
    $title = isset($semarSource) ? 'Input Kebutuhan Pasien' : 'Tambah Pasien';
@endphp
@extends('layouts.admin-blade')

@section('content')
    <div class="rounded-2xl border border-gray-200/70 bg-gray-50 shadow-sm">
        <div class="mx-auto max-w-7xl px-4 py-8 sm:px-6 lg:px-8">
            <div class="mb-8 flex items-center justify-between gap-4">
                <div class="flex items-center gap-4">
                    <div class="flex h-12 w-12 items-center justify-center rounded-xl bg-cyan-50 text-cyan-600">
                        <i class="ti ti-user" style="font-size:1.5rem;" aria-hidden="true"></i>
                    </div>
                    <div>
                        <h1 class="text-3xl font-bold text-gray-900">{{ isset($semarSource) ? 'Input Kebutuhan Pasien' : 'Tambah Pasien' }}</h1>
                    </div>
                </div>
                <a href="{{ route('pasiens.index', isset($semarSource) ? ['tahun' => $semarYear] : []) }}" class="inline-flex h-10 items-center gap-2 rounded-lg border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 shadow-sm transition hover:bg-gray-50">Batal</a>
            </div>

            @if (isset($semarSource))
                <div class="mb-6 rounded-lg border border-cyan-200 bg-cyan-50 p-4 text-sm text-cyan-900">
                    <p class="font-semibold">Data pasien dari Semar Betul ({{ $semarYear }})</p>
                    <p class="mt-1">
                        Isian di bawah sudah diisi dari data <span class="font-medium">{{ $semarSource['name'] ?? '-' }}</span>.
                        Lengkapi kolom yang kosong (terutama tanggal lahir) dan isi tab <span class="font-medium">Kebutuhan</span> sebelum menyimpan.
                    </p>
                </div>
            @endif

            @include('pasiens._form', [
                'formAction' => route('pasiens.store'),
                'formMethod' => 'POST',
                'submitLabel' => isset($semarSource) ? 'Simpan Pasien & Kebutuhan' : 'Simpan Pasien',
                'cancelHref' => route('pasiens.index', isset($semarSource) ? ['tahun' => $semarYear] : []),
                'showSemarButton' => ! isset($semarSource),
            ])
        </div>
    </div>
@endsection
