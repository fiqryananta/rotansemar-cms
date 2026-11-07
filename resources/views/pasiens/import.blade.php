@php
    $title = 'Import Pasien';
@endphp
@extends('layouts.admin-blade')

@section('content')
    <div class="rounded-2xl border border-gray-200/70 bg-gray-50 shadow-sm">
        <div class="mx-auto max-w-7xl px-4 py-8 sm:px-6 lg:px-8">
            <div class="mb-8 flex items-start gap-4">
                <div class="flex h-12 w-12 items-center justify-center rounded-xl bg-cyan-50 text-cyan-600">
                    <i class="ti ti-download" style="font-size:1.5rem;" aria-hidden="true"></i>
                </div>
                <div>
                    <h1 class="text-3xl font-bold text-gray-900">Import Pasien</h1>
                    <p class="mt-1 text-sm text-gray-500">Upload data pasien dalam format template Excel</p>
                </div>
            </div>

            <div class="grid gap-6 lg:grid-cols-3">
                <div class="rounded-lg border border-gray-200 bg-white p-6 shadow-sm lg:col-span-2">
                    <h2 class="mb-4 text-lg font-semibold text-gray-900">Upload File</h2>
                    <form method="POST" action="{{ route('pasiens.import.store') }}" enctype="multipart/form-data" class="space-y-4">
                        @csrf
                        <div>
                            <label for="file" class="block text-sm font-medium text-gray-700">File Excel</label>
                            <input id="file" name="file" type="file" accept=".xlsx,.xls,.csv" class="mt-1 block w-full rounded-md border border-gray-300 bg-white px-3 py-2 text-sm" />
                            @error('file')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                        </div>

                        <div class="flex flex-wrap items-center gap-3">
                            <button type="submit" class="inline-flex h-10 items-center rounded-md bg-cyan-600 px-4 text-sm font-medium text-white transition hover:bg-cyan-700">Import Data</button>
                            <a href="{{ route('pasiens.import.template') }}" class="inline-flex h-10 items-center rounded-md border border-cyan-300 bg-cyan-50 px-4 text-sm font-medium text-cyan-700 transition hover:bg-cyan-100">Download Template</a>
                            <a href="{{ route('pasiens.index') }}" class="inline-flex h-10 items-center rounded-md border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 transition hover:bg-gray-50">Kembali ke daftar pasien</a>
                        </div>
                    </form>

                    @if (!empty($importFatal))
                        <div class="mt-6 rounded-md border border-red-200 bg-red-50 p-4 text-sm text-red-800">
                            <p class="font-medium">Import dibatalkan</p>
                            <p class="mt-1">{{ $importFatal }}</p>
                        </div>
                    @endif

                    @if (!empty($importSummary))
                        <div class="mt-6 rounded-md border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-800">
                            <p class="font-medium">Ringkasan Import</p>
                            <p class="mt-1">Total baris: {{ $importSummary['total'] }}</p>
                            <p>Berhasil tambah: {{ $importSummary['inserted'] }}</p>
                            <p>Berhasil update: {{ $importSummary['updated'] }}</p>
                            <p>Dilewati: {{ $importSummary['skipped'] }}</p>
                        </div>
                    @endif

                    @if (!empty($importErrors))
                        <div class="mt-4 rounded-md border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800">
                            <p class="font-medium">Detail Baris Dilewati</p>
                            <ul class="mt-2 list-disc space-y-1 pl-4">
                                @foreach (array_slice($importErrors, 0, 20) as $message)
                                    <li>{{ $message }}</li>
                                @endforeach
                            </ul>
                            @if (count($importErrors) > 20)
                                <p class="mt-2">Menampilkan 20 error pertama dari {{ count($importErrors) }} baris.</p>
                            @endif
                        </div>
                    @endif
                </div>

                <div class="rounded-lg border border-gray-200 bg-white p-6 shadow-sm">
                    <h2 class="mb-3 text-lg font-semibold text-gray-900">Format Template</h2>
                    <p class="mb-3 text-sm text-gray-600">Formatnya mengikuti template SemarBetul, ditambah 3 kolom kebutuhan. Kolom yang wajib terisi:</p>
                    <ul class="space-y-2 text-sm text-gray-700">
                        @foreach ($templateColumns as $column)
                            <li class="rounded bg-gray-50 px-2 py-1 font-mono text-xs">{{ $column }}</li>
                        @endforeach
                        <li class="rounded bg-gray-50 px-2 py-1 font-mono text-xs">age / birth_date</li>
                    </ul>
                    <p class="mt-4 text-xs text-gray-500">gender: L atau P.</p>
                    <p class="mt-1 text-xs text-gray-500">Tanggal: format YYYY-MM-DD atau tanggal Excel.</p>
                    <p class="mt-1 text-xs text-gray-500">Kolom Ya/Tidak diisi Ya atau Tidak.</p>
                    <p class="mt-1 text-xs text-gray-500">faskes, puskesmas wilker, regency (kecamatan), village (kelurahan), pekerjaan, pekerjaan_kepala_keluarga, jenis, jenis_penanganan, dan opd diisi nama. Nama yang tidak ada di master data membuat barisnya dilewati, jadi unduh template dan pilih dari dropdown supaya tidak salah ketik.</p>
                    <p class="mt-1 text-xs text-gray-500">Kolom village, jenis_penanganan, dan opd mengikuti kolom induknya. Isi regency dulu sebelum memilih kelurahan, jenis dulu sebelum memilih jenis_penanganan, lalu jenis_penanganan sebelum memilih opd.</p>
                    <p class="mt-1 text-xs text-gray-500">jenis_penanganan, opd, dan detail_kebutuhan opsional. Kalau salah satunya dikosongkan, pasien tetap diimpor tetapi tidak masuk Rekap Jenis Kebutuhan maupun Tindak Lanjut.</p>
                    <p class="mt-1 text-xs text-gray-500">Kolom lain di luar template diabaikan. Unduh template untuk melihat susunan kolom lengkap.</p>
                </div>
            </div>
        </div>
    </div>
@endsection
