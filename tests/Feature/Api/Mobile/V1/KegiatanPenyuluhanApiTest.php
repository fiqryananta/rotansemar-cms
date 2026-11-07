<?php

namespace Tests\Feature\Api\Mobile\V1;

use App\Models\Faskes;
use App\Models\Kecamatan;
use App\Models\Kelurahan;
use App\Models\Pasien;
use App\Models\Puskesmas;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class KegiatanPenyuluhanApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            \Database\Seeders\PermissionSeeder::class,
            \Database\Seeders\RoleSeeder::class,
        ]);
    }

    public function test_options_endpoint_returns_semar_betul_options(): void
    {
        [$user, , , , $kecamatan] = $this->makePuskesmasUser();

        $response = $this->actingAs($user, 'sanctum')->getJson(
            '/api/mobile/v1/kegiatan-penyuluhan/options'
        );

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.jabatan.0', 'Promkes')
            ->assertJsonPath('data.materi.0', 'TBC')
            ->assertJsonPath('data.media_penyuluhan.0', 'Media Cetak')
            ->assertJsonPath('data.sasaran.0', 'Bapak-bapak')
            ->assertJsonPath('data.lingkup.0', 'Dawis')
            ->assertJsonPath('data.kecamatan.0.id', $kecamatan->id)
            ->assertJsonPath('data.kecamatan.0.name', $kecamatan->name);
    }

    public function test_kelurahan_endpoint_filters_by_kecamatan(): void
    {
        [$user, , , , $kecamatan, $kelurahan] = $this->makePuskesmasUser();
        $otherKecamatan = Kecamatan::query()->create(['name' => 'Kecamatan Lain']);
        Kelurahan::query()->create([
            'kecamatan_id' => $otherKecamatan->id,
            'name' => 'Kelurahan Lain',
        ]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/mobile/v1/kegiatan-penyuluhan/kelurahan?kecamatan_id='.$kecamatan->id)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $kelurahan->id)
            ->assertJsonPath('data.0.name', $kelurahan->name);
    }

    public function test_patient_endpoint_filters_by_kecamatan_and_kelurahan(): void
    {
        [$user, $pasien, $faskes, $puskesmas, $kecamatan, $kelurahan] = $this->makePuskesmasUser();
        $otherKecamatan = Kecamatan::query()->create(['name' => 'Kecamatan Lain']);
        $otherKelurahan = Kelurahan::query()->create([
            'kecamatan_id' => $otherKecamatan->id,
            'name' => 'Kelurahan Lain',
        ]);
        Pasien::query()->create([
            'name' => 'Pasien Wilayah Lain',
            'nik' => '3501010101010002',
            'birth_date' => '2000-01-01',
            'gender' => 'laki-laki',
            'faskes_id' => $faskes->id,
            'puskesmas_id' => $puskesmas->id,
            'kecamatan_id' => $otherKecamatan->id,
            'kelurahan_id' => $otherKelurahan->id,
            'address' => 'Alamat Lain',
            'treatment_status' => 'terlaksana',
        ]);

        $this->actingAs($user, 'sanctum')
            ->getJson(
                '/api/mobile/v1/kegiatan-penyuluhan/pasien?kecamatan_id='.$kecamatan->id
                .'&kelurahan_id='.$kelurahan->id
            )
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $pasien->id)
            ->assertJsonPath('data.0.name', $pasien->name)
            ->assertJsonPath('data.0.nik', $pasien->nik);
    }

    public function test_store_kegiatan_stores_semar_betul_fields(): void
    {
        Storage::fake('public');

        [$user, $pasien, , , $kecamatan, $kelurahan] = $this->makePuskesmasUser();

        $response = $this->actingAs($user, 'sanctum')->postJson(
            '/api/mobile/v1/kegiatan-penyuluhan',
            [
                'nama_kegiatan' => 'Penyuluhan TBC di Posyandu',
                'tanggal_kegiatan' => now()->toDateString(),
                'kecamatan_id' => $kecamatan->id,
                'kelurahan_id' => $kelurahan->id,
                'pasien_id' => $pasien->id,
                'jabatan' => 'Promkes',
                'materi' => 'TBC',
                'media_penyuluhan' => 'Media Audio Visual',
                'lingkup' => 'Posyandu',
                'sasaran' => 'Ibu-ibu',
                'jumlah_sasaran' => 25,
                'lokasi_kegiatan' => 'Posyandu Melati',
                'koordinat_lokasi' => '-7.250445, 112.768845',
                'uraian_kegiatan' => 'Edukasi pencegahan TBC.',
                'foto_kegiatan' => [UploadedFile::fake()->image('kegiatan.jpg')],
            ]
        );

        $response
            ->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.kecamatan_id', $kecamatan->id)
            ->assertJsonPath('data.kecamatan_name', $kecamatan->name)
            ->assertJsonPath('data.kelurahan_id', $kelurahan->id)
            ->assertJsonPath('data.kelurahan_name', $kelurahan->name)
            ->assertJsonPath('data.pasien_id', $pasien->id)
            ->assertJsonPath('data.pasien_name', $pasien->name)
            ->assertJsonPath('data.jabatan', 'Promkes')
            ->assertJsonPath('data.materi', 'TBC')
            ->assertJsonPath('data.media_penyuluhan', 'Media Audio Visual')
            ->assertJsonPath('data.lingkup', 'Posyandu')
            ->assertJsonPath('data.sasaran', 'Ibu-ibu');

        $this->assertDatabaseHas('kegiatan_penyuluhans', [
            'kecamatan_id' => $kecamatan->id,
            'kelurahan_id' => $kelurahan->id,
            'pasien_id' => $pasien->id,
            'jabatan' => 'Promkes',
            'materi' => 'TBC',
            'media_penyuluhan' => 'Media Audio Visual',
            'lingkup' => 'Posyandu',
            'sasaran' => 'Ibu-ibu',
        ]);
    }

    public function test_store_rejects_option_outside_semar_betul_master(): void
    {
        Storage::fake('public');

        [$user] = $this->makePuskesmasUser();

        $this->actingAs($user, 'sanctum')->postJson(
            '/api/mobile/v1/kegiatan-penyuluhan',
            [
                'nama_kegiatan' => 'Penyuluhan Tidak Valid',
                'tanggal_kegiatan' => now()->toDateString(),
                'jabatan' => 'Jabatan Tidak Terdaftar',
                'materi' => 'TBC',
                'sasaran' => 'Ibu-ibu',
                'jumlah_sasaran' => 10,
                'lokasi_kegiatan' => 'Balai Desa',
                'uraian_kegiatan' => 'Uji validasi opsi.',
                'foto_kegiatan' => [UploadedFile::fake()->image('kegiatan.jpg')],
            ]
        )->assertStatus(422)->assertJsonValidationErrors('jabatan');
    }

    public function test_index_includes_region_and_patient_names(): void
    {
        Storage::fake('public');

        [$user, $pasien, , , $kecamatan, $kelurahan] = $this->makePuskesmasUser();

        $this->actingAs($user, 'sanctum')->postJson(
            '/api/mobile/v1/kegiatan-penyuluhan',
            [
                'nama_kegiatan' => 'Penyuluhan Wilayah',
                'tanggal_kegiatan' => now()->toDateString(),
                'kecamatan_id' => $kecamatan->id,
                'kelurahan_id' => $kelurahan->id,
                'pasien_id' => $pasien->id,
                'sasaran' => 'Kader',
                'jumlah_sasaran' => 12,
                'lokasi_kegiatan' => 'Balai RW',
                'koordinat_lokasi' => '-7.250445, 112.768845',
                'uraian_kegiatan' => 'Uji daftar kegiatan.',
                'foto_kegiatan' => [UploadedFile::fake()->image('kegiatan.jpg')],
            ]
        )->assertStatus(201);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/mobile/v1/kegiatan-penyuluhan?per_page=10')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.0.kecamatan_name', $kecamatan->name)
            ->assertJsonPath('data.0.kelurahan_name', $kelurahan->name)
            ->assertJsonPath('data.0.pasien_name', $pasien->name);
    }

    private function makePuskesmasUser(): array
    {
        $faskes = Faskes::query()->create(['name' => 'Faskes Tes']);
        $puskesmas = Puskesmas::query()->create(['name' => 'Puskesmas Tes']);
        $kecamatan = Kecamatan::query()->create(['name' => 'Kecamatan Tes']);
        $kelurahan = Kelurahan::query()->create([
            'kecamatan_id' => $kecamatan->id,
            'name' => 'Kelurahan Tes',
        ]);

        $user = User::factory()->create([
            'faskes_id' => $faskes->id,
            'puskesmas_id' => $puskesmas->id,
        ]);
        $user->assignRole('Puskesmas');

        $pasien = Pasien::query()->create([
            'name' => 'Pasien Uji',
            'nik' => '3501010101010001',
            'birth_date' => '2000-01-01',
            'gender' => 'laki-laki',
            'faskes_id' => $faskes->id,
            'puskesmas_id' => $puskesmas->id,
            'kecamatan_id' => $kecamatan->id,
            'kelurahan_id' => $kelurahan->id,
            'address' => 'Alamat Uji',
            'treatment_status' => 'terlaksana',
        ]);

        return [$user, $pasien, $faskes, $puskesmas, $kecamatan, $kelurahan];
    }
}
