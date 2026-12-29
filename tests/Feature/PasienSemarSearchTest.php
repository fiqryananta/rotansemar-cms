<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PasienSemarSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            PermissionSeeder::class,
            RoleSeeder::class,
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
        $rows = [
            [
                'pasien' => '58497',
                'tb_03' => '3374-2026-0001',
                'no_cm' => 'CM-0001',
                'name' => 'Budi Santoso',
                'nik' => '3501010101010002',
                'age' => '45',
                'gender' => 'L',
                'puskesmas' => 'Puskesmas Bulu Lor',
                'faskes' => 'RSUD K.R.M.T Wongsonegoro',
                'regency' => 'Tugu',
                'village' => 'Mangkang Kulon',
                'address' => 'RT 4 RW 4',
                'pekerjaan' => 'Tidak Bekerja',
                'nama_kepala_keluarga' => 'SUNARDI',
                'pekerjaan_kepala_keluarga' => 'Pegawai Swasta',
                'pola_asuh' => 'Baik',
                'status_pernikahan_orang_tua' => 'Kawin',
                'status_hamil' => 'Tidak',
                'perilaku_merokok' => 'Tidak',
                'anggota_keluarga_merokok' => 'Ya',
                'kepemilikan_jkn' => 'Ya',
                'mendapatkan_bantuan' => 'Tidak',
            ],
            [
                'pasien' => '58498',
                'no_cm' => 'CM-0002',
                'name' => 'Budi Hartono',
                'nik' => '3******123123',
                'gender' => 'P',
            ],
        ];

        Http::fake(function (ClientRequest $request) use ($rows) {
            if (str_ends_with($request->url(), '/kunjungan/pasien')) {
                $data = $request->data();
                $this->assertSame(2026, $data['tahun']);

                $needle = mb_strtolower(trim((string) ($data['search'] ?? '')));
                $filtered = array_values(array_filter($rows, function ($row) use ($needle) {
                    $nik = preg_replace('/[^0-9*]/', '', (string) ($row['nik'] ?? '')) ?? '';

                    return str_contains(mb_strtolower((string) $row['name']), $needle)
                        || str_contains($nik, $needle)
                        || str_contains(mb_strtolower((string) ($row['no_cm'] ?? '')), $needle)
                        || str_contains(mb_strtolower((string) ($row['tb_03'] ?? '')), $needle);
                }));

                usort($filtered, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

                return Http::response([
                    'status' => true,
                    'info' => 'ok',
                    'data' => $filtered,
                    'meta' => [
                        'tahun' => 2026,
                        'total' => count($filtered),
                        'page' => 1,
                        'per_page' => 20,
                        'total_pages' => count($filtered) > 0 ? 1 : 0,
                        'has_next' => false,
                    ],
                ]);
            }

            return Http::response(['status' => false, 'info' => 'tidak dipakai'], 500);
        });
    }

    public function test_search_by_name_maps_semar_fields(): void
    {
        $this->fakeSemarPatients();

        $response = $this->actingAs($this->admin())
            ->getJson(route('pasiens.semar.search', ['q' => 'budi', 'tahun' => 2026]));

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.name', 'Budi Hartono')
            ->assertJsonPath('data.0.no_cm', 'CM-0002')
            ->assertJsonPath('data.0.nik_complete', false)
            ->assertJsonPath('data.1.name', 'Budi Santoso')
            ->assertJsonPath('data.1.nik', '3501010101010002')
            ->assertJsonPath('data.1.no_cm', 'CM-0001')
            ->assertJsonPath('data.1.nik_complete', true)
            ->assertJsonPath('data.1.already_registered', false)
            ->assertJsonPath('data.1.gender', 'L')
            ->assertJsonPath('data.1.kecamatan', 'Tugu')
            ->assertJsonPath('data.1.kelurahan', 'Mangkang Kulon')
            ->assertJsonPath('data.1.pekerjaan', 'Tidak Bekerja')
            ->assertJsonPath('data.1.nama_kepala_keluarga', 'SUNARDI')
            ->assertJsonPath('data.1.status_pernikahan_orang_tua', 'Kawin')
            ->assertJsonPath('data.1.kepemilikan_jkn', 'Ya');
    }

    public function test_search_by_partial_nik(): void
    {
        $this->fakeSemarPatients();

        $response = $this->actingAs($this->admin())
            ->getJson(route('pasiens.semar.search', ['q' => '350101', 'tahun' => 2026]));

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Budi Santoso');
    }

    public function test_search_by_cm_number(): void
    {
        $this->fakeSemarPatients();

        $response = $this->actingAs($this->admin())
            ->getJson(route('pasiens.semar.search', ['q' => 'CM-0002', 'tahun' => 2026]));

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Budi Hartono')
            ->assertJsonPath('data.0.no_cm', 'CM-0002');
    }

    public function test_search_requires_at_least_three_characters(): void
    {
        $this->actingAs($this->admin())
            ->getJson(route('pasiens.semar.search', ['q' => 'bu']))
            ->assertStatus(422);
    }

    public function test_search_fails_when_semar_is_unavailable(): void
    {
        Http::fake([
            '*' => Http::response(['status' => false, 'info' => 'server down'], 500),
        ]);

        $this->actingAs($this->admin())
            ->getJson(route('pasiens.semar.search', ['q' => 'budi']))
            ->assertStatus(502)
            ->assertJsonPath('success', false);
    }

    public function test_search_requires_create_permission(): void
    {
        $this->fakeSemarPatients();

        $user = User::factory()->create();

        $this->actingAs($user)
            ->getJson(route('pasiens.semar.search', ['q' => 'budi']))
            ->assertForbidden();
    }

    public function test_create_page_shows_semar_button_and_modal(): void
    {
        $response = $this->actingAs($this->admin())->get(route('pasiens.create'));

        $response->assertOk()
            ->assertSee('Tambahkan Pasien Dari Semar Betul')
            ->assertSee('semar-pasien-modal', false)
            ->assertSee('Cari NIK atau nama pasien...');
    }
}
