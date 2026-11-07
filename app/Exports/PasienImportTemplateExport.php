<?php

namespace App\Exports;

use App\Imports\PasienImport;
use App\Models\Faskes;
use App\Models\JenisKebutuhan;
use App\Models\JenisPenanganan;
use App\Models\Kecamatan;
use App\Models\Kelurahan;
use App\Models\Opd;
use App\Models\Pekerjaan;
use App\Models\Puskesmas;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\NamedRange;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Template import pasien dengan susunan kolom yang sama seperti file contoh
 * SemarBetul, ditambah kolom jenis_penanganan, opd, dan detail_kebutuhan untuk
 * membuat baris pasien_kebutuhans.
 *
 * Kolom data master diisi dropdown yang sumbernya master data di database:
 * faskes, puskesmas wilker, regency (kecamatan), village (kelurahan),
 * pekerjaan, pekerjaan_kepala_keluarga, jenis, jenis_penanganan, dan opd.
 * Daftar pilihannya ditaruh di lembar tersembunyi "_data" supaya lembar utama
 * tetap selebar 62 kolom.
 *
 * Tiga kolom di antaranya bertingkat (relasional):
 * - village mengikuti regency,
 * - jenis_penanganan mengikuti jenis,
 * - opd mengikuti jenis_penanganan.
 * Caranya: tiap induk punya daftar anak sendiri sebagai named range, lalu data
 * validation memakai INDIRECT(VLOOKUP(...)) untuk memilih named range sesuai
 * isi kolom induknya. Selama kolom induk belum diisi, dropdown anak kosong.
 */
class PasienImportTemplateExport implements FromArray, WithEvents, WithTitle
{
    /** Nama lembar data master tersembunyi. */
    public const DATA_SHEET = '_data';

    /** Nama range kosong; dipakai saat kolom induk belum diisi. */
    private const EMPTY_RANGE = 'pilihan_kosong';

    /** Baris terakhir yang diberi dropdown, supaya pengguna bisa menambah baris. */
    private const LAST_DATA_ROW = 1000;

    /**
     * Named range yang akan didaftarkan: nama => rentang absolut di lembar data.
     *
     * @var array<string, string>
     */
    private array $namedRanges = [];

    public function title(): string
    {
        return 'Import Pasien';
    }

    public function array(): array
    {
        return [
            PasienImport::COLUMNS,
            $this->exampleRow(),
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $worksheet = $event->sheet->getDelegate();
                $spreadsheet = $worksheet->getParentOrThrow();

                $dataSheet = $this->buildDataSheet($spreadsheet);

                $this->defineNamedRanges($spreadsheet, $dataSheet);
                $this->applyValidations($worksheet);
                $this->styleHeader($worksheet);
            },
        ];
    }

    /**
     * Satu baris contoh. Nilainya diambil dari master data yang benar-benar ada
     * supaya berkas template bisa langsung di-import, dan sel kosong kalau
     * master datanya memang belum diisi.
     */
    private function exampleRow(): array
    {
        $faskes = Faskes::query()->orderBy('id')->value('name') ?? '';
        $puskesmas = Puskesmas::query()->orderBy('id')->value('name') ?? '';
        $pekerjaan = Pekerjaan::query()->orderBy('id')->value('name') ?? '';

        $kelurahan = Kelurahan::query()->with('kecamatan:id,name')->orderBy('id')->first();
        $kecamatan = $kelurahan?->kecamatan?->name ?? (Kecamatan::query()->orderBy('id')->value('name') ?? '');

        // Rantai jenis -> penanganan -> OPD dipilih dari data yang relasinya
        // lengkap, supaya contohnya lolos validasi import.
        $jenis = '';
        $penanganan = '';
        $opd = '';

        foreach (JenisKebutuhan::query()->with('jenisPenanganans.opds:id,name')->orderBy('id')->get() as $kandidat) {
            $jp = $kandidat->jenisPenanganans->first();

            if ($jp === null || $jp->opds->isEmpty()) {
                continue;
            }

            $jenis = $kandidat->name;
            $penanganan = $jp->name;
            $opd = $jp->opds->first()->name;

            break;
        }

        return [
            $puskesmas,                     // puskesmas wilker
            '',                             // pasien (ID lama, tidak dipakai)
            '3374010101010001',             // nik
            'Budi Santoso',                 // name
            30,                             // age -> dipakai menurunkan birth_date
            'L',                            // gender: L / P
            $faskes,                        // faskes
            '',                             // status (tidak dipakai)
            'Semarang',                     // city
            $kecamatan,                     // regency -> kecamatan
            $kelurahan?->name ?? '',        // village -> kelurahan
            'Jl. Contoh No. 1',             // address
            '',                             // telp (tidak dipakai)
            '',                             // hasil_diagnosis (tidak dipakai)
            '2026-05-10',                   // date_start -> treatment_start_date
            '2026-05-10',                   // tgl_kunjungan -> visit_date
            'Tidak',                        // status_hamil
            'Tidak ada',                    // penyakit
            $pekerjaan,                     // pekerjaan
            'Contoh tempat kerja',          // tempat_kerja
            'Budi Santoso',                 // nama_kepala_keluarga
            $pekerjaan,                     // pekerjaan_kepala_keluarga
            '< 1.000.000',                  // total_pendapatan_keluarga_per_bulan
            '',                             // pola_asuh
            'Kawin',                        // status_pernikahan (tidak dipakai)
            'Nikah',                        // status_pernikahan_orang_tua
            3,                              // jumlah_anggota_keluarga (tidak dipakai)
            'Ya',                           // kepemilikan_jkn
            'Tidak',                        // perilaku_merokok
            'Tidak',                        // anggota_keluarga_merokok
            'Tidak',                        // mendapatkan_bantuan
            'Lengkap',                      // status_imunisasi
            'Normal',                       // status_gizi
            'Pribadi',                      // status_rumah
            45,                             // luas_rumah
            'BAIK',                         // tipe_rumah
            'Ada',                          // langit-langit
            'Permanen',                     // dinding
            'Baik',                         // lantai
            'Ada',                          // jendela_kamar_tidur
            'Ada',                          // jendela_ruang_keluarga
            'Baik',                         // ventilasi
            'Ada',                          // lubang_asap_dapur
            'Baik',                         // pencahayaan
            'Ada',                          // sarana_air_bersih
            'Ada',                          // jamban
            'Ada',                          // sarana_pembuangan_air_limbah
            'Ada',                          // sarana_pembuangan_sampah
            'Petugas',                      // sampah
            'Setiap hari dibuka',           // membuka_jendela_kamar_tidur (tidak dipakai)
            'Setiap hari dibuka',           // membuka_jendela_ruang_keluarga
            'Setiap hari',                  // membersihkan_rumah
            'Setiap hari ke jamban',        // membuang_tinja
            'Dibuang ke tempat sampah',     // membuang_sampah
            'Setiap hari CTPS',             // kebiasaan_ctps
            'Tidak',                        // memiliki_hewan_ternak
            '',                             // kandang_hewan
            'Bersedia',                     // bantuan -> willing_to_help
            $jenis,                         // jenis -> jenis kebutuhan pasien
            $penanganan,                    // jenis_penanganan
            $opd,                           // opd
            '',                             // detail_kebutuhan
        ];
    }

    /**
     * Lembar bantu berisi semua daftar pilihan:
     * - kolom A-G: daftar datar untuk dropdown biasa,
     * - kolom H: satu sel kosong (named range pilihan_kosong),
     * - tabel peta dan daftar per induk untuk dropdown bertingkat.
     *
     * Daftar per induk ditaruh di kolom masing-masing (satu kolom per kecamatan,
     * per jenis kebutuhan, dan per jenis penanganan) lalu diberi named range,
     * sebab data validation hanya bisa menunjuk rentang, bukan hasil filter.
     */
    private function buildDataSheet(Spreadsheet $spreadsheet): Worksheet
    {
        $worksheet = $spreadsheet->createSheet();
        $worksheet->setTitle(self::DATA_SHEET);

        $flat = [
            'faskes' => Faskes::query()->orderBy('id')->pluck('name')->all(),
            'puskesmas' => Puskesmas::query()->orderBy('id')->pluck('name')->all(),
            'pekerjaan' => Pekerjaan::query()->orderBy('id')->pluck('name')->all(),
            'jenis_kebutuhan' => JenisKebutuhan::query()->orderBy('id')->pluck('name')->all(),
            'jenis_penanganan' => JenisPenanganan::query()->orderBy('id')->pluck('name')->all(),
            'opd' => Opd::query()->orderBy('id')->pluck('name')->all(),
            'kecamatan' => Kecamatan::query()->orderBy('id')->pluck('name')->all(),
        ];

        foreach ($flat as $key => $names) {
            $this->writeListColumn($worksheet, $this->flatColumn($key), $names, 'daftar_' . $key);
        }

        $nextColumn = 9; // J, setelah kolom A-H.

        // Daftar kelurahan per kecamatan, lalu tabel peta kecamatan -> nama range.
        $kelurahanPerKecamatan = Kelurahan::query()
            ->orderBy('kecamatan_id')
            ->orderBy('id')
            ->get(['id', 'name', 'kecamatan_id'])
            ->groupBy('kecamatan_id');

        $mapRows = [];
        foreach (Kecamatan::query()->orderBy('id')->get(['id', 'name']) as $kecamatan) {
            $names = $kelurahanPerKecamatan->get($kecamatan->id, collect())->pluck('name')->all();

            if ($names === []) {
                $mapRows[] = [$kecamatan->name, self::EMPTY_RANGE];
                continue;
            }

            $rangeName = 'kel_' . $kecamatan->id;
            $this->writeListColumn($worksheet, $nextColumn++, $names, $rangeName);
            $mapRows[] = [$kecamatan->name, $rangeName];
        }

        $this->writeMapTable($worksheet, $nextColumn, 'peta_kecamatan', $mapRows);
        $nextColumn += 3; // dua kolom tabel + satu kolom pemisah

        // Daftar jenis penanganan per jenis kebutuhan.
        $mapRows = [];
        foreach (JenisKebutuhan::query()->with('jenisPenanganans:id,name')->orderBy('id')->get() as $jenis) {
            $names = $jenis->jenisPenanganans->pluck('name')->all();

            if ($names === []) {
                $mapRows[] = [$jenis->name, self::EMPTY_RANGE];
                continue;
            }

            $rangeName = 'jp_' . $jenis->id;
            $this->writeListColumn($worksheet, $nextColumn++, $names, $rangeName);
            $mapRows[] = [$jenis->name, $rangeName];
        }

        $this->writeMapTable($worksheet, $nextColumn, 'peta_jenis', $mapRows);
        $nextColumn += 3;

        // Daftar OPD per jenis penanganan.
        $mapRows = [];
        foreach (JenisPenanganan::query()->with('opds:id,name')->orderBy('id')->get() as $penanganan) {
            $names = $penanganan->opds->pluck('name')->all();

            if ($names === []) {
                $mapRows[] = [$penanganan->name, self::EMPTY_RANGE];
                continue;
            }

            $rangeName = 'opd_' . $penanganan->id;
            $this->writeListColumn($worksheet, $nextColumn++, $names, $rangeName);
            $mapRows[] = [$penanganan->name, $rangeName];
        }

        $this->writeMapTable($worksheet, $nextColumn, 'peta_penanganan', $mapRows);

        $worksheet->setSheetState(Worksheet::SHEETSTATE_HIDDEN);

        return $worksheet;
    }

    /**
     * Kolom (1-based) untuk daftar datar di lembar data.
     */
    private function flatColumn(string $key): int
    {
        return [
            'faskes' => 1,
            'puskesmas' => 2,
            'pekerjaan' => 3,
            'jenis_kebutuhan' => 4,
            'jenis_penanganan' => 5,
            'opd' => 6,
            'kecamatan' => 7,
        ][$key];
    }

    /**
     * Tulis satu daftar sebagai satu kolom, mulai baris 1, lalu catat named
     * range-nya. Daftar kosong dilewati supaya dropdown-nya tidak dipasang.
     *
     * @param  array<int, string>  $names
     */
    private function writeListColumn(Worksheet $worksheet, int $columnIndex, array $names, string $rangeName): void
    {
        if ($names === []) {
            return;
        }

        $letter = Coordinate::stringFromColumnIndex($columnIndex);

        foreach ($names as $offset => $name) {
            $worksheet->setCellValueExplicit(
                $letter . ($offset + 1),
                $name,
                DataType::TYPE_STRING
            );
        }

        $this->namedRanges[$rangeName] = $this->absoluteRange($letter . '1:' . $letter . count($names));
    }

    /**
     * Tabel dua kolom: nama induk di kolom kiri, nama named range anak di kolom
     * kanan. Tabel ini yang dibaca VLOOKUP saat menentukan daftar anak.
     *
     * @param  array<int, array{0: string, 1: string}>  $rows
     */
    private function writeMapTable(Worksheet $worksheet, int $columnIndex, string $rangeName, array $rows): void
    {
        $from = Coordinate::stringFromColumnIndex($columnIndex);
        $to = Coordinate::stringFromColumnIndex($columnIndex + 1);

        foreach ($rows as $offset => [$name, $childRange]) {
            $line = $offset + 1;
            $worksheet->setCellValueExplicit($from . $line, $name, DataType::TYPE_STRING);
            $worksheet->setCellValueExplicit($to . $line, $childRange, DataType::TYPE_STRING);
        }

        $this->namedRanges[$rangeName] = $this->absoluteRange(
            $from . '1:' . $to . max(count($rows), 1)
        );
    }

    /**
     * Ubah "A1:B5" menjadi "$A$1:$B$5". Rentang named range harus absolut,
     * kalau tidak Excel menggesernya mengikuti sel aktif.
     */
    private function absoluteRange(string $range): string
    {
        return implode(':', array_map(
            fn (string $cell) => Coordinate::absoluteCoordinate($cell),
            explode(':', $range)
        ));
    }

    /**
     * Daftarkan semua named range ke workbook. Nama range harus diawali huruf
     * atau garis bawah, jadi tidak ada yang dimulai dengan angka.
     */
    private function defineNamedRanges(Spreadsheet $spreadsheet, Worksheet $dataSheet): void
    {
        $spreadsheet->addNamedRange(new NamedRange(
            self::EMPTY_RANGE,
            $dataSheet,
            $this->absoluteRange('H1')
        ));

        foreach ($this->namedRanges as $name => $range) {
            $spreadsheet->addNamedRange(new NamedRange($name, $dataSheet, $range));
        }
    }

    /**
     * Tempelkan dropdown ke kolom data master pada lembar utama.
     *
     * Dropdown bertingkat memakai INDIRECT(VLOOKUP(...)): VLOOKUP mencari nama
     * named range anak milik induk yang dipilih, lalu INDIRECT mengubah nama itu
     * menjadi rentang. Kalau induknya kosong atau tidak dikenal, IFERROR
     * mengembalikan pilihan_kosong sehingga dropdown tampil kosong -- bukan
     * error -- sampai kolom induk diisi.
     */
    private function applyValidations(Worksheet $worksheet): void
    {
        $columns = array_flip(PasienImport::COLUMNS);

        $flat = [
            'puskesmas wilker' => ['daftar_puskesmas', 'Puskesmas', 'Pilih puskesmas dari master data.'],
            'faskes' => ['daftar_faskes', 'Faskes', 'Pilih faskes dari master data.'],
            'pekerjaan' => ['daftar_pekerjaan', 'Pekerjaan', 'Pilih pekerjaan dari master data.'],
            'pekerjaan_kepala_keluarga' => ['daftar_pekerjaan', 'Pekerjaan Kepala Keluarga', 'Pilih pekerjaan dari master data.'],
            'jenis' => ['daftar_jenis_kebutuhan', 'Jenis Kebutuhan', 'Pilih jenis kebutuhan dari master data.'],
            'regency' => ['daftar_kecamatan', 'Kecamatan', 'Pilih kecamatan dari master data.'],
        ];

        foreach ($flat as $column => [$range, $title, $prompt]) {
            if (! isset($this->namedRanges[$range])) {
                continue;
            }

            $this->applyValidation(
                $worksheet,
                $columns[$column] + 1,
                $range,
                $title,
                $prompt
            );
        }

        // Dua dropdown berikut mengikuti isi kolom induknya.
        $this->applyFollowingValidation(
            $worksheet,
            $columns['village'] + 1,
            $columns['regency'] + 1,
            'peta_kecamatan',
            'Kelurahan',
            'Pilih kecamatan dulu di kolom regency.'
        );

        $this->applyFollowingValidation(
            $worksheet,
            $columns['jenis_penanganan'] + 1,
            $columns['jenis'] + 1,
            'peta_jenis',
            'Jenis Penanganan',
            'Pilih jenis kebutuhan dulu di kolom jenis.'
        );

        $this->applyFollowingValidation(
            $worksheet,
            $columns['opd'] + 1,
            $columns['jenis_penanganan'] + 1,
            'peta_penanganan',
            'OPD',
            'Pilih jenis penanganan dulu di kolom jenis_penanganan.'
        );
    }

    /**
     * Dropdown yang daftarnya mengikuti nilai di kolom lain.
     */
    private function applyFollowingValidation(
        Worksheet $worksheet,
        int $columnIndex,
        int $parentColumnIndex,
        string $mapRange,
        string $title,
        string $prompt
    ): void {
        $parentColumn = Coordinate::stringFromColumnIndex($parentColumnIndex);

        $formula = 'INDIRECT(IFERROR(VLOOKUP($' . $parentColumn . '2,' . $mapRange . ',2,FALSE),"' . self::EMPTY_RANGE . '"))';

        $this->applyValidation($worksheet, $columnIndex, $formula, $title, $prompt);
    }

    /**
     * Pasang satu data validation sepanjang kolom data.
     */
    private function applyValidation(
        Worksheet $worksheet,
        int $columnIndex,
        string $formula,
        string $title,
        string $prompt
    ): void {
        $letter = Coordinate::stringFromColumnIndex($columnIndex);

        $validation = new DataValidation();
        $validation->setType(DataValidation::TYPE_LIST);
        $validation->setErrorStyle(DataValidation::STYLE_STOP);
        $validation->setAllowBlank(true);
        $validation->setShowDropDown(true);
        $validation->setShowErrorMessage(true);
        $validation->setShowInputMessage(true);
        $validation->setErrorTitle('Nilai tidak valid');
        $validation->setError('Pilih salah satu nilai yang tersedia. Nama yang tidak ada di master data akan ditolak saat import.');
        $validation->setPromptTitle($title);
        $validation->setPrompt($prompt);
        $validation->setFormula1($formula);

        $worksheet->setDataValidation($letter . '2:' . $letter . self::LAST_DATA_ROW, $validation);
    }

    /**
     * Baris judul ditebalkan dan dibekukan supaya tetap terlihat saat digulir.
     */
    private function styleHeader(Worksheet $worksheet): void
    {
        $lastColumn = Coordinate::stringFromColumnIndex(count(PasienImport::COLUMNS));

        $worksheet->getStyle('A1:' . $lastColumn . '1')->getFont()->setBold(true);
        $worksheet->freezePane('A2');
        $worksheet->setAutoFilter('A1:' . $lastColumn . '1');
    }
}
