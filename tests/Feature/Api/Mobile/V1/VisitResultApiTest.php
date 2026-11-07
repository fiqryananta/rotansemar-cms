<?php

namespace Tests\Feature\Api\Mobile\V1;

use App\Models\Faskes;
use App\Models\Kecamatan;
use App\Models\Kelurahan;
use App\Models\MedicationPickup;
use App\Models\Pasien;
use App\Models\Puskesmas;
use App\Models\User;
use App\Models\VisitResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VisitResultApiTest extends TestCase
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

    public function test_wilker_patients_excludes_patients_with_existing_ikas(): void
    {
        [$user, $pasien, $faskes, $puskesmas, $kecamatan, $kelurahan] = $this->makePuskesmasUser();
        $visited = $this->makePasien('Pasien Sudah IKAS', '3501010101010002', $faskes, $puskesmas, $kecamatan, $kelurahan);

        VisitResult::query()->create([
            'pasien_id' => $visited->id,
            'faskes_id' => $faskes->id,
            'visit_type' => 'investigasi_kasus',
            'visit_date' => now()->toDateString(),
            'investigation_status' => 'terlaksana',
            'user_id' => $user->id,
        ]);

        $response = $this->actingAs($user, 'sanctum')->getJson(
            '/api/mobile/v1/wilker/patients?without_visit_type=investigasi_kasus&per_page=25'
        );

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $pasien->id);
    }

    public function test_store_visit_result_stores_investigation_fields(): void
    {
        [$user, $pasien] = $this->makePuskesmasUser();

        $response = $this->actingAs($user, 'sanctum')->postJson(
            '/api/mobile/v1/faskes/visit-results',
            [
                'pasien_id' => $pasien->id,
                'visit_type' => 'investigasi_kasus',
                'visit_date' => now()->toDateString(),
                'investigation_status' => 'penderita_tidak_ditemukan',
                'respondent_name' => 'Budi',
                'respondent_relation' => 'saudara',
                'findings' => 'Penderita tidak berada di rumah.',
                'follow_up' => 'Jadwalkan kunjungan ulang.',
            ]
        );

        $response
            ->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.investigation_status', 'penderita_tidak_ditemukan')
            ->assertJsonPath('data.respondent_name', 'Budi')
            ->assertJsonPath('data.respondent_relation', 'saudara');

        $this->assertDatabaseHas('visit_results', [
            'pasien_id' => $pasien->id,
            'visit_type' => 'investigasi_kasus',
            'investigation_status' => 'penderita_tidak_ditemukan',
            'respondent_name' => 'Budi',
            'respondent_relation' => 'saudara',
        ]);
    }

    public function test_store_visit_result_requires_investigation_status_for_ikas(): void
    {
        [$user, $pasien] = $this->makePuskesmasUser();

        $this->actingAs($user, 'sanctum')->postJson(
            '/api/mobile/v1/faskes/visit-results',
            [
                'pasien_id' => $pasien->id,
                'visit_type' => 'investigasi_kasus',
                'visit_date' => now()->toDateString(),
            ]
        )->assertStatus(422);
    }

    public function test_store_home_visit_requires_home_visit_fields(): void
    {
        [$user, $pasien] = $this->makePuskesmasUser();

        $this->actingAs($user, 'sanctum')->postJson(
            '/api/mobile/v1/faskes/visit-results',
            [
                'pasien_id' => $pasien->id,
                'visit_type' => 'kunjungan_rumah',
                'visit_date' => now()->toDateString(),
            ]
        )->assertStatus(422);
    }

    public function test_store_home_visit_stores_home_visit_fields(): void
    {
        [$user, $pasien] = $this->makePuskesmasUser();

        $response = $this->actingAs($user, 'sanctum')->postJson(
            '/api/mobile/v1/faskes/visit-results',
            [
                'pasien_id' => $pasien->id,
                'visit_type' => 'kunjungan_rumah',
                'visit_date' => now()->toDateString(),
                'visit_number' => 3,
                'mangkir' => 'tidak_pernah',
                'general_condition' => 'ada_keluhan',
                'findings' => 'Pasien batuk ringan.',
                'follow_up' => 'Lanjutkan pengobatan.',
            ]
        );

        $response
            ->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.visit_number', 3)
            ->assertJsonPath('data.mangkir', 'tidak_pernah')
            ->assertJsonPath('data.general_condition', 'ada_keluhan');

        $this->assertDatabaseHas('visit_results', [
            'pasien_id' => $pasien->id,
            'visit_type' => 'kunjungan_rumah',
            'visit_number' => 3,
            'mangkir' => 'tidak_pernah',
            'general_condition' => 'ada_keluhan',
        ]);
    }

    public function test_visit_results_list_includes_investigation_fields(): void
    {
        [$user, $pasien, $faskes] = $this->makePuskesmasUser();

        VisitResult::query()->create([
            'pasien_id' => $pasien->id,
            'faskes_id' => $faskes->id,
            'visit_type' => 'investigasi_kasus',
            'visit_date' => now()->toDateString(),
            'investigation_status' => 'alamat_tidak_ditemukan',
            'respondent_name' => 'Siti',
            'respondent_relation' => 'orang_tua',
            'user_id' => $user->id,
        ]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/mobile/v1/faskes/visit-results?visit_type=investigasi_kasus')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.0.investigation_status', 'alamat_tidak_ditemukan')
            ->assertJsonPath('data.0.respondent_name', 'Siti')
            ->assertJsonPath('data.0.respondent_relation', 'orang_tua');
    }

    public function test_wilker_patients_filters_mangkir_patients(): void
    {
        [$user, $pasien, $faskes, $puskesmas, $kecamatan, $kelurahan] = $this->makePuskesmasUser();
        $notMangkir = $this->makePasien(
            'Pasien Terjadwal',
            '3501010101010002',
            $faskes,
            $puskesmas,
            $kecamatan,
            $kelurahan
        );

        MedicationPickup::query()->create([
            'pasien_id' => $pasien->id,
            'faskes_id' => $faskes->id,
            'puskesmas_id' => $puskesmas->id,
            'scheduled_date' => now()->subDays(5)->toDateString(),
            'status' => 'menunggu',
        ]);

        MedicationPickup::query()->create([
            'pasien_id' => $notMangkir->id,
            'faskes_id' => $faskes->id,
            'puskesmas_id' => $puskesmas->id,
            'scheduled_date' => now()->addDays(5)->toDateString(),
            'status' => 'menunggu',
        ]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/mobile/v1/wilker/patients?mangkir_patients=1&per_page=25')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $pasien->id);
    }

    public function test_store_mangkir_visit_requires_jenis_and_tanggal(): void
    {
        [$user, $pasien] = $this->makePuskesmasUser();

        $this->actingAs($user, 'sanctum')->postJson(
            '/api/mobile/v1/faskes/visit-results',
            [
                'pasien_id' => $pasien->id,
                'visit_type' => 'kunjungan_mangkir',
                'visit_date' => now()->toDateString(),
            ]
        )->assertStatus(422);
    }

    public function test_store_mangkir_visit_stores_semar_betul_fields(): void
    {
        [$user, $pasien] = $this->makePuskesmasUser();

        $mangkirDate = now()->subDays(10)->toDateString();
        $informationDate = now()->subDays(6)->toDateString();

        $response = $this->actingAs($user, 'sanctum')->postJson(
            '/api/mobile/v1/faskes/visit-results',
            [
                'pasien_id' => $pasien->id,
                'visit_type' => 'kunjungan_mangkir',
                'visit_date' => now()->toDateString(),
                'mangkir_visit_type' => 'putus_obat',
                'mangkir_date' => $mangkirDate,
                'information_date' => $informationDate,
                'investigation_status' => 'terlaksana',
                'respondent_name' => 'Rina',
                'respondent_relation' => 'anak',
                'collection_method' => 'telepon',
                'mangkir_cause' => 'faskes_terlalu_jauh',
                'conclusion' => 'tidak_melanjutkan_pengobatan',
                'findings' => 'Pasien tidak mengambil obat.',
                'follow_up' => 'Dirujuk ulang ke puskesmas.',
            ]
        );

        $response
            ->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.mangkir_visit_type', 'putus_obat')
            ->assertJsonPath('data.mangkir_date', $mangkirDate)
            ->assertJsonPath('data.information_date', $informationDate)
            ->assertJsonPath('data.collection_method', 'telepon')
            ->assertJsonPath('data.mangkir_cause', 'faskes_terlalu_jauh')
            ->assertJsonPath('data.conclusion', 'tidak_melanjutkan_pengobatan');

        $this->assertDatabaseHas('visit_results', [
            'pasien_id' => $pasien->id,
            'visit_type' => 'kunjungan_mangkir',
            'mangkir_visit_type' => 'putus_obat',
            'investigation_status' => 'terlaksana',
            'collection_method' => 'telepon',
            'mangkir_cause' => 'faskes_terlalu_jauh',
            'conclusion' => 'tidak_melanjutkan_pengobatan',
        ]);
    }

    public function test_store_mangkir_visit_requires_information_date_three_days_after_mangkir_date(): void
    {
        [$user, $pasien] = $this->makePuskesmasUser();

        $this->actingAs($user, 'sanctum')->postJson(
            '/api/mobile/v1/faskes/visit-results',
            [
                'pasien_id' => $pasien->id,
                'visit_type' => 'kunjungan_mangkir',
                'visit_date' => now()->toDateString(),
                'mangkir_visit_type' => 'mangkir',
                'mangkir_date' => now()->subDays(10)->toDateString(),
                'information_date' => now()->subDays(9)->toDateString(),
            ]
        )->assertStatus(422);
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

        $pasien = $this->makePasien(
            'Pasien Uji',
            '3501010101010001',
            $faskes,
            $puskesmas,
            $kecamatan,
            $kelurahan
        );

        return [$user, $pasien, $faskes, $puskesmas, $kecamatan, $kelurahan];
    }

    private function makePasien(
        string $name,
        string $nik,
        Faskes $faskes,
        Puskesmas $puskesmas,
        Kecamatan $kecamatan,
        Kelurahan $kelurahan
    ): Pasien {
        return Pasien::query()->create([
            'name' => $name,
            'nik' => $nik,
            'birth_date' => '2000-01-01',
            'gender' => 'laki-laki',
            'faskes_id' => $faskes->id,
            'puskesmas_id' => $puskesmas->id,
            'kecamatan_id' => $kecamatan->id,
            'kelurahan_id' => $kelurahan->id,
            'address' => 'Alamat Uji',
            'treatment_status' => 'terlaksana',
        ]);
    }
}
