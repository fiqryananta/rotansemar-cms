<?php

namespace Tests\Feature\Api\Mobile\V1;

use App\Models\JenisKebutuhan;
use App\Models\JenisPenanganan;
use App\Models\Opd;
use App\Models\Pasien;
use App\Models\PasienKebutuhan;
use App\Models\Faskes;
use App\Models\Puskesmas;
use App\Models\Kecamatan;
use App\Models\Kelurahan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class KebutuhanApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_show_kebutuhan_returns_detail_for_allowed_user(): void
    {
        $this->seed([\Database\Seeders\PermissionSeeder::class, \Database\Seeders\RoleSeeder::class]);

        [$user, $kebutuhan] = $this->makeUserAndKebutuhan();

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/mobile/v1/kebutuhans/' . $kebutuhan->id);

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $kebutuhan->id)
            ->assertJsonPath('data.opd', $kebutuhan->opd->name)
            ->assertJsonPath('data.verification_status', 'pending');
    }

    public function test_verify_updates_status_for_allowed_user(): void
    {
        $this->seed([\Database\Seeders\PermissionSeeder::class, \Database\Seeders\RoleSeeder::class]);

        [$user, $kebutuhan] = $this->makeUserAndKebutuhan();

        $response = $this->actingAs($user, 'sanctum')
            ->patchJson('/api/mobile/v1/kebutuhans/' . $kebutuhan->id . '/verify', [
                'status' => 'proses',
            ]);

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.verification_status', 'proses');

        $this->assertDatabaseHas('pasien_kebutuhans', [
            'id' => $kebutuhan->id,
            'verification_status' => 'proses',
        ]);
    }

    public function test_add_follow_up_creates_history_and_photos(): void
    {
        Storage::fake('public');
        $this->seed([\Database\Seeders\PermissionSeeder::class, \Database\Seeders\RoleSeeder::class]);

        [$user, $kebutuhan] = $this->makeUserAndKebutuhan('proses');

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/mobile/v1/kebutuhans/' . $kebutuhan->id . '/follow-ups', [
                'keterangan' => 'Update penanganan mobile',
                'fotos' => [
                    UploadedFile::fake()->image('foto-1.jpg'),
                    UploadedFile::fake()->image('foto-2.png'),
                ],
            ]);

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(2, 'data.fotos');

        $this->assertDatabaseHas('pasien_kebutuhan_tindak_lanjuts', [
            'pasien_kebutuhan_id' => $kebutuhan->id,
            'user_id' => $user->id,
            'keterangan' => 'Update penanganan mobile',
        ]);

        $this->assertDatabaseCount('tindak_lanjut_fotos', 2);
    }

    public function test_mark_done_requires_existing_follow_up(): void
    {
        $this->seed([\Database\Seeders\PermissionSeeder::class, \Database\Seeders\RoleSeeder::class]);

        [$user, $kebutuhan] = $this->makeUserAndKebutuhan('proses');

        $response = $this->actingAs($user, 'sanctum')
            ->patchJson('/api/mobile/v1/kebutuhans/' . $kebutuhan->id . '/mark-done');

        $response
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->assertDatabaseHas('pasien_kebutuhans', [
            'id' => $kebutuhan->id,
            'verification_status' => 'proses',
        ]);
    }

    public function test_mark_done_success_when_follow_up_exists(): void
    {
        Storage::fake('public');
        $this->seed([\Database\Seeders\PermissionSeeder::class, \Database\Seeders\RoleSeeder::class]);

        [$user, $kebutuhan] = $this->makeUserAndKebutuhan('proses');

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/mobile/v1/kebutuhans/' . $kebutuhan->id . '/follow-ups', [
                'keterangan' => 'Follow up awal',
                'fotos' => [UploadedFile::fake()->image('foto.jpg')],
            ])
            ->assertOk();

        $response = $this->actingAs($user, 'sanctum')
            ->patchJson('/api/mobile/v1/kebutuhans/' . $kebutuhan->id . '/mark-done');

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.verification_status', 'selesai');

        $this->assertDatabaseHas('pasien_kebutuhans', [
            'id' => $kebutuhan->id,
            'verification_status' => 'selesai',
        ]);
    }

    public function test_kebutuhan_forbidden_for_other_opd_user(): void
    {
        $this->seed([\Database\Seeders\PermissionSeeder::class, \Database\Seeders\RoleSeeder::class]);

        [$ownerUser, $kebutuhan] = $this->makeUserAndKebutuhan();

        $otherOpd = Opd::query()->create(['name' => 'OPD Lain']);
        $otherUser = User::factory()->create([
            'opd_id' => $otherOpd->id,
        ]);
        $otherUser->assignRole('OPD');

        $this->actingAs($otherUser, 'sanctum')
            ->getJson('/api/mobile/v1/kebutuhans/' . $kebutuhan->id)
            ->assertStatus(403)
            ->assertJsonPath('success', false);
    }

    public function test_index_returns_kebutuhan_scoped_to_user_opd(): void
    {
        $this->seed([\Database\Seeders\PermissionSeeder::class, \Database\Seeders\RoleSeeder::class]);

        [$user, $kebutuhan] = $this->makeUserAndKebutuhan();

        $otherOpd = Opd::query()->create(['name' => 'OPD Lain']);
        $otherJenisKebutuhan = JenisKebutuhan::query()->create(['name' => 'Kebutuhan Lain']);
        $otherJenisPenanganan = JenisPenanganan::query()->create(['name' => 'Penanganan Lain']);
        $otherKebutuhan = PasienKebutuhan::query()->create([
            'pasien_id' => $kebutuhan->pasien_id,
            'jenis_kebutuhan_id' => $otherJenisKebutuhan->id,
            'jenis_penanganan_id' => $otherJenisPenanganan->id,
            'opd_id' => $otherOpd->id,
            'need_detail' => 'Kebutuhan OPD lain',
            'verification_status' => 'pending',
        ]);

        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/mobile/v1/kebutuhans?per_page=10');

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $kebutuhan->id)
            ->assertJsonPath('data.0.verification_status_label', 'Menunggu Verifikasi')
            ->assertJsonPath('data.0.pasien.name', $kebutuhan->pasien->name)
            ->assertJsonPath('data.0.tindak_lanjut_count', 0);

        $this->assertNotSame($kebutuhan->id, $otherKebutuhan->id);
    }

    public function test_index_filters_by_status(): void
    {
        $this->seed([\Database\Seeders\PermissionSeeder::class, \Database\Seeders\RoleSeeder::class]);

        [$user] = $this->makeUserAndKebutuhan('selesai');

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/mobile/v1/kebutuhans?status=pending')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/mobile/v1/kebutuhans?status=selesai')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.verification_status', 'selesai')
            ->assertJsonPath('data.0.is_terminal', true);
    }

    public function test_add_follow_up_updates_verification_status_when_status_sent(): void
    {
        Storage::fake('public');
        $this->seed([\Database\Seeders\PermissionSeeder::class, \Database\Seeders\RoleSeeder::class]);

        [$user, $kebutuhan] = $this->makeUserAndKebutuhan('pending');

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/mobile/v1/kebutuhans/' . $kebutuhan->id . '/follow-ups', [
                'keterangan' => 'Sudah dihubungi OPD.',
                'status' => 'pending_bantuan',
                'fotos' => [UploadedFile::fake()->image('bukti.jpg')],
            ]);

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'pending_bantuan')
            ->assertJsonPath('data.verification_status', 'pending_bantuan');

        $this->assertDatabaseHas('pasien_kebutuhans', [
            'id' => $kebutuhan->id,
            'verification_status' => 'pending_bantuan',
        ]);

        $this->assertDatabaseHas('pasien_kebutuhan_tindak_lanjuts', [
            'pasien_kebutuhan_id' => $kebutuhan->id,
            'status' => 'pending_bantuan',
        ]);
    }

    public function test_detail_marks_terminal_kebutuhan_as_not_creatable(): void
    {
        $this->seed([\Database\Seeders\PermissionSeeder::class, \Database\Seeders\RoleSeeder::class]);

        [$user, $kebutuhan] = $this->makeUserAndKebutuhan('selesai');

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/mobile/v1/kebutuhans/' . $kebutuhan->id)
            ->assertOk()
            ->assertJsonPath('data.is_terminal', true)
            ->assertJsonPath('data.can_create_follow_up', false)
            ->assertJsonPath('data.can_mark_done', false);
    }

    public function test_puskesmas_role_can_view_but_cannot_add_follow_up(): void
    {
        Storage::fake('public');
        $this->seed([\Database\Seeders\PermissionSeeder::class, \Database\Seeders\RoleSeeder::class]);

        [$ownerUser, $kebutuhan] = $this->makeUserAndKebutuhan('proses');

        $puskesmasUser = User::query()->find($ownerUser->id);
        $puskesmasUser->puskesmas_id = $kebutuhan->pasien->puskesmas_id;
        $puskesmasUser->save();
        $puskesmasUser->syncRoles(['Puskesmas']);

        $this->actingAs($puskesmasUser, 'sanctum')
            ->getJson('/api/mobile/v1/kebutuhans/' . $kebutuhan->id)
            ->assertOk()
            ->assertJsonPath('data.can_create_follow_up', false)
            ->assertJsonPath('data.can_mark_done', false);

        $this->actingAs($puskesmasUser, 'sanctum')
            ->postJson('/api/mobile/v1/kebutuhans/' . $kebutuhan->id . '/follow-ups', [
                'keterangan' => 'Tidak boleh tersimpan.',
                'fotos' => [UploadedFile::fake()->image('bukti.jpg')],
            ])
            ->assertStatus(403)
            ->assertJsonPath('success', false);

        $this->assertDatabaseCount('pasien_kebutuhan_tindak_lanjuts', 0);
    }

    private function makeUserAndKebutuhan(string $status = 'pending'): array
    {
        $opd = Opd::query()->create(['name' => 'OPD Tes']);
        $jenisKebutuhan = JenisKebutuhan::query()->create(['name' => 'Kebutuhan Tes']);
        $jenisPenanganan = JenisPenanganan::query()->create(['name' => 'Penanganan Tes']);
        $faskes = Faskes::query()->create(['name' => 'Faskes Tes']);
        $puskesmas = Puskesmas::query()->create(['name' => 'Puskesmas Tes']);
        $kecamatan = Kecamatan::query()->create(['name' => 'Kecamatan Tes']);
        $kelurahan = Kelurahan::query()->create([
            'kecamatan_id' => $kecamatan->id,
            'name' => 'Kelurahan Tes',
        ]);

        $user = User::factory()->create([
            'opd_id' => $opd->id,
        ]);
        $user->assignRole('OPD');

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
            'coordinates' => '-7.801389,110.364722',
            'economic_status' => 'sederhana',
            'family_head_name' => 'Kepala Keluarga Uji',
            'family_head_nik' => '3501010101010002',
            'family_income_range' => '>1000000',
            'patient_relationship' => 'pasien-sendiri',
            'tb_so_ro' => 1,
            'treatment_start_date' => '2026-01-10',
            'visit_date' => '2026-01-12',
            'information_date' => '2026-01-14',
            'treatment_status' => 'terlaksana',
            'nutritional_status' => 'normal',
        ]);

        $kebutuhan = PasienKebutuhan::query()->create([
            'pasien_id' => $pasien->id,
            'jenis_kebutuhan_id' => $jenisKebutuhan->id,
            'opd_id' => $opd->id,
            'jenis_penanganan_id' => $jenisPenanganan->id,
            'need_detail' => 'Detail kebutuhan',
            'verification_status' => $status,
        ]);

        return [$user, $kebutuhan];
    }
}
