<?php

namespace Tests\Feature\Api\Mobile\V1;

use App\Models\Faskes;
use App\Models\Kecamatan;
use App\Models\Kelurahan;
use App\Models\MedicationPickup;
use App\Models\Pasien;
use App\Models\Puskesmas;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MedicationPickupApiTest extends TestCase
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

    public function test_index_returns_pickups_within_a_multi_day_range(): void
    {
        [$user, $pasien, $faskes] = $this->makeUserAndPasien();

        $this->makePickup($pasien, $faskes, '2026-01-01', 1);
        $this->makePickup($pasien, $faskes, '2026-01-05', 2);
        $this->makePickup($pasien, $faskes, '2026-01-20', 3);

        $response = $this->actingAs($user, 'sanctum')->getJson(
            '/api/mobile/v1/faskes/medication-pickups?start_date=2026-01-01&end_date=2026-01-10'
        );

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.pickup_number', 1)
            ->assertJsonPath('data.0.scheduled_date', '2026-01-01')
            ->assertJsonPath('data.1.pickup_number', 2)
            ->assertJsonPath('data.1.scheduled_date', '2026-01-05');
    }

    public function test_index_rejects_end_date_before_start_date(): void
    {
        [$user] = $this->makeUserAndPasien();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/mobile/v1/faskes/medication-pickups?start_date=2026-01-10&end_date=2026-01-01')
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_terrealisasi_creates_the_next_pickup_automatically(): void
    {
        [$user, $pasien, $faskes] = $this->makeUserAndPasien();

        $pickup = $this->makePickup($pasien, $faskes, now()->toDateString(), 5);
        $nextDate = now()->addDays(14)->toDateString();

        $response = $this->actingAs($user, 'sanctum')->patchJson(
            '/api/mobile/v1/faskes/medication-pickups/' . $pickup->id . '/status',
            [
                'status' => 'terrealisasi',
                'actual_date' => now()->toDateString(),
                'next_pickup_date' => $nextDate,
            ]
        );

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.next_pickup.pickup_number', 6)
            ->assertJsonPath('data.next_pickup.scheduled_date', $nextDate);

        $nextPickup = MedicationPickup::query()
            ->where('pasien_id', $pasien->id)
            ->whereDate('scheduled_date', $nextDate)
            ->first();

        $this->assertNotNull($nextPickup);
        $this->assertSame(6, $nextPickup->pickup_number);
        $this->assertSame('menunggu', $nextPickup->status);
    }

    public function test_terrealisasi_does_not_duplicate_an_existing_next_pickup(): void
    {
        [$user, $pasien, $faskes] = $this->makeUserAndPasien();

        $pickup = $this->makePickup($pasien, $faskes, now()->toDateString(), 5);
        $nextDate = now()->addDays(14)->toDateString();
        $this->makePickup($pasien, $faskes, $nextDate, 6);

        $this->actingAs($user, 'sanctum')->patchJson(
            '/api/mobile/v1/faskes/medication-pickups/' . $pickup->id . '/status',
            [
                'status' => 'terrealisasi',
                'actual_date' => now()->toDateString(),
                'next_pickup_date' => $nextDate,
            ]
        )->assertOk();

        $this->assertSame(
            1,
            MedicationPickup::query()
                ->where('pasien_id', $pasien->id)
                ->whereDate('scheduled_date', $nextDate)
                ->count()
        );
    }

    public function test_faskes_list_returns_master_faskes(): void
    {
        [$user] = $this->makeUserAndPasien();

        Faskes::query()->create(['name' => 'Faskes Tujuan']);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/mobile/v1/faskes/list')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(2, 'data')
            ->assertJsonStructure(['data' => [['id', 'name']]]);
    }

    public function test_pindah_stores_target_faskes_and_plan_date(): void
    {
        [$user, $pasien, $faskes] = $this->makeUserAndPasien();
        $target = Faskes::query()->create(['name' => 'Faskes Baru']);
        $pickup = $this->makePickup($pasien, $faskes, now()->toDateString(), 1);
        $planDate = now()->addDays(7)->toDateString();

        $this->actingAs($user, 'sanctum')->patchJson(
            '/api/mobile/v1/faskes/medication-pickups/' . $pickup->id . '/status',
            [
                'status' => 'pindah',
                'transfer_date' => now()->toDateString(),
                'next_pickup_date' => $planDate,
                'target_faskes_id' => $target->id,
                'notes' => 'Pindah domisili.',
            ]
        )->assertOk();

        $pickup->refresh();
        $this->assertSame('pindah', $pickup->status);
        $this->assertSame($target->id, $pickup->target_faskes_id);
        $this->assertSame($planDate, $pickup->next_pickup_date?->toDateString());

        $this->assertDatabaseHas('pasiens', [
            'id' => $pasien->id,
            'faskes_id' => $target->id,
        ]);
    }

    public function test_obat_terakhir_requires_plan_date_and_stores_it(): void
    {
        [$user, $pasien, $faskes] = $this->makeUserAndPasien();
        $pickup = $this->makePickup($pasien, $faskes, now()->toDateString(), 1);
        $url = '/api/mobile/v1/faskes/medication-pickups/' . $pickup->id . '/status';

        $this->actingAs($user, 'sanctum')->patchJson($url, [
            'status' => 'obat_terakhir',
            'notes' => 'Obat habis.',
        ])->assertStatus(422);

        $planDate = now()->addDays(10)->toDateString();

        $this->actingAs($user, 'sanctum')->patchJson($url, [
            'status' => 'obat_terakhir',
            'notes' => 'Obat habis.',
            'next_pickup_date' => $planDate,
        ])->assertOk();

        $pickup->refresh();
        $this->assertSame('obat_terakhir', $pickup->status);
        $this->assertSame($planDate, $pickup->next_pickup_date?->toDateString());

        $this->assertDatabaseHas('pasiens', [
            'id' => $pasien->id,
            'treatment_status' => 'selesai',
        ]);
    }

    public function test_gagal_requires_notes_and_closes_treatment(): void
    {
        [$user, $pasien, $faskes] = $this->makeUserAndPasien();

        $pickup = $this->makePickup($pasien, $faskes, now()->toDateString(), 1);

        $this->actingAs($user, 'sanctum')->patchJson(
            '/api/mobile/v1/faskes/medication-pickups/' . $pickup->id . '/status',
            ['status' => 'gagal']
        )->assertStatus(422);

        $this->actingAs($user, 'sanctum')->patchJson(
            '/api/mobile/v1/faskes/medication-pickups/' . $pickup->id . '/status',
            ['status' => 'gagal', 'notes' => 'Pengobatan dinyatakan gagal.']
        )->assertOk();

        $this->assertDatabaseHas('medication_pickups', [
            'id' => $pickup->id,
            'status' => 'gagal',
            'notes' => 'Pengobatan dinyatakan gagal.',
        ]);

        $this->assertDatabaseHas('pasiens', [
            'id' => $pasien->id,
            'treatment_status' => 'selesai',
        ]);
    }

    private function makeUserAndPasien(): array
    {
        $faskes = Faskes::query()->create(['name' => 'Faskes Tes']);
        $puskesmas = Puskesmas::query()->create(['name' => 'Puskesmas Tes']);
        $kecamatan = Kecamatan::query()->create(['name' => 'Kecamatan Tes']);
        $kelurahan = Kelurahan::query()->create([
            'kecamatan_id' => $kecamatan->id,
            'name' => 'Kelurahan Tes',
        ]);

        $user = User::factory()->create(['faskes_id' => $faskes->id]);
        $user->assignRole('Faskes');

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

        return [$user, $pasien, $faskes];
    }

    private function makePickup(Pasien $pasien, Faskes $faskes, string $scheduledDate, int $number): MedicationPickup
    {
        return MedicationPickup::query()->create([
            'pasien_id' => $pasien->id,
            'faskes_id' => $faskes->id,
            'scheduled_date' => $scheduledDate,
            'pickup_number' => $number,
            'status' => 'menunggu',
        ]);
    }
}
