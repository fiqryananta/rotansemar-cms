<?php

namespace Tests\Feature;

use App\Models\Faskes;
use App\Models\Kecamatan;
use App\Models\Kelurahan;
use App\Models\Pasien;
use App\Models\Puskesmas;
use App\Models\User;
use Database\Seeders\FaskesSeeder;
use Database\Seeders\KecamatanSeeder;
use Database\Seeders\KelurahanSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PuskesmasSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PasienSemarListTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            PermissionSeeder::class,
            RoleSeeder::class,
            FaskesSeeder::class,
            PuskesmasSeeder::class,
            KecamatanSeeder::class,
            KelurahanSeeder::class,
        ]);

        config([
            'services.semar_betul.username' => 'test-user',
            'services.semar_betul.password' => 'test-secret',
            'services.semar_betul.base_url' => 'https://semar.test/tb/api',
        ]);

        Cache::flush();
    }

    private function admin(): User
    {
        $user = User::factory()->create();
        $user->assignRole('Admin');

        return $user;
    }

    private function fakeSemarPatients(): void
    {
        Http::fake(function (ClientRequest $request) {
            if (str_ends_with($request->url(), '/kunjungan')) {
                return Http::response([
                    'status' => true,
                    'info' => 'ok',
                    'data' => [
                        [
                            'pasien' => '58497',
                            'tb_03' => '3374-2026-0001',
                            'no_cm' => 'CM-0001',
                            'name' => 'Budi Santoso',
                            'nik' => "'3501010101010002",
                            'gender' => 'L',
                            'puskesmas' => 'Puskesmas Bulu Lor',
                            'faskes' => 'RSUD K.R.M.T Wongsonegoro',
                            'regency' => 'Tugu',
                            'village' => 'Banyumanik',
                            'address' => 'Jl. Contoh No. 1',
                            'tgl_kunjungan' => '2026-01-02',
                        ],
                        [
                            'pasien' => '58498',
                            'tb_03' => '3374-2026-0002',
                            'no_cm' => 'CM-0002',
                            'name' => 'Siti Aminah',
                            'nik' => "'3501010101010003",
                            'gender' => 'P',
                            'puskesmas' => 'Puskesmas Lain',
                            'regency' => 'Tugu',
                            'village' => 'Banyumanik',
                            'address' => 'Jl. Contoh No. 2',
                            'tgl_kunjungan' => '2026-01-03',
                        ],
                        [
                            'pasien' => '58499',
                            'no_cm' => 'CM-0003',
                            'name' => 'Pasien Masked',
                            'nik' => "'3******123123",
                            'gender' => 'P',
                            'puskesmas' => 'Puskesmas Bulu Lor',
                        ],
                    ],
                    'meta' => ['total_pages' => 1, 'has_next' => false],
                ]);
            }

            return Http::response(['status' => false, 'info' => 'tidak dipakai'], 500);
        });
    }

    private function localPasien(string $nik = '3501010101010002'): Pasien
    {
        $kelurahan = Kelurahan::query()->where('name', 'Banyumanik')->firstOrFail();

        return Pasien::create([
            'name' => 'Budi Santoso',
            'nik' => $nik,
            'birth_date' => '1980-01-01',
            'gender' => 'laki-laki',
            'faskes_id' => Faskes::query()->firstOrFail()->id,
            'puskesmas_id' => Puskesmas::query()->firstOrFail()->id,
            'kecamatan_id' => Kecamatan::query()->where('name', 'Tugu')->firstOrFail()->id,
            'kelurahan_id' => $kelurahan->id,
            'address' => 'Jl. Contoh No. 1',
        ]);
    }

    public function test_admin_list_menampilkan_pasien_semar_dan_tombol_input_kebutuhan(): void
    {
        $this->fakeSemarPatients();

        $response = $this->actingAs($this->admin())
            ->get(route('pasiens.index', ['tahun' => 2026]));

        $response->assertOk()
            ->assertSee('Budi Santoso')
            ->assertSee('Siti Aminah')
            ->assertSee('Pasien Masked')
            ->assertSee('CM-0001')
            ->assertSee('CM-0002')
            ->assertSee('CM-0003')
            ->assertSee('Belum di Rotan Semar')
            ->assertSee('NIK tidak lengkap di Semar Betul')
            ->assertSee(route('pasiens.semar.input', ['semarCode' => '58497', 'tahun' => 2026]), false)
            ->assertSee(route('pasiens.semar.input', ['semarCode' => '58498', 'tahun' => 2026]), false);
    }

    public function test_pencarian_bisa_memakai_nomor_cm(): void
    {
        $this->fakeSemarPatients();

        $response = $this->actingAs($this->admin())
            ->get(route('pasiens.index', ['tahun' => 2026, 'search' => 'CM-0002']));

        $response->assertOk()
            ->assertSee('Siti Aminah')
            ->assertDontSee('Budi Santoso');
    }

    public function test_pasien_yang_sudah_lokal_tidak_menampilkan_tombol_input_kebutuhan(): void
    {
        $this->fakeSemarPatients();
        $local = $this->localPasien();

        $response = $this->actingAs($this->admin())
            ->get(route('pasiens.index', ['tahun' => 2026]));

        $response->assertOk()
            ->assertSee('Detail')
            ->assertSee(route('pasiens.show', $local->id), false)
            ->assertDontSee(route('pasiens.semar.input', ['semarCode' => '58497', 'tahun' => 2026]), false)
            ->assertSee(route('pasiens.semar.input', ['semarCode' => '58498', 'tahun' => 2026]), false);
    }

    public function test_input_kebutuhan_menampilkan_form_terisi_data_semar(): void
    {
        $this->fakeSemarPatients();

        $response = $this->actingAs($this->admin())
            ->get(route('pasiens.semar.input', ['semarCode' => '58497', 'tahun' => 2026]));

        $response->assertOk()
            ->assertSee('Input Kebutuhan Pasien')
            ->assertSee('Data pasien dari Semar Betul')
            ->assertSee('value="Budi Santoso"', false)
            ->assertSee('value="3501010101010002"', false)
            ->assertSee('Jl. Contoh No. 1');
    }

    public function test_input_kebutuhan_mengarah_ke_edit_jika_pasien_sudah_ada(): void
    {
        $this->fakeSemarPatients();
        $local = $this->localPasien();

        $this->actingAs($this->admin())
            ->get(route('pasiens.semar.input', ['semarCode' => '58497', 'tahun' => 2026]))
            ->assertRedirect(route('pasiens.edit', $local));
    }

    public function test_input_kebutuhan_menolak_nik_tidak_lengkap(): void
    {
        $this->fakeSemarPatients();

        $this->actingAs($this->admin())
            ->get(route('pasiens.semar.input', ['semarCode' => '58499', 'tahun' => 2026]))
            ->assertRedirect(route('pasiens.index', ['tahun' => 2026]))
            ->assertSessionHas('error');
    }

    public function test_daftar_pasien_dibatasi_wilayah_puskesmas(): void
    {
        $this->fakeSemarPatients();

        $user = User::factory()->create([
            'puskesmas_id' => Puskesmas::query()->firstOrFail()->id,
        ]);
        $user->assignRole('Puskesmas');

        $response = $this->actingAs($user)->get(route('pasiens.index', ['tahun' => 2026]));

        $response->assertOk()
            ->assertSee('Budi Santoso')
            ->assertDontSee('Siti Aminah');
    }

    public function test_input_kebutuhan_membutuhkan_permission_create(): void
    {
        $this->fakeSemarPatients();

        $user = User::factory()->create();
        $user->assignRole('Kecamatan');

        $this->actingAs($user)
            ->get(route('pasiens.semar.input', ['semarCode' => '58497', 'tahun' => 2026]))
            ->assertForbidden();
    }
}
