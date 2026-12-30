<?php

namespace Tests\Feature\Api\Mobile\V1;

use App\Models\Faskes;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SemarJadwalApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            \Database\Seeders\PermissionSeeder::class,
            \Database\Seeders\RoleSeeder::class,
        ]);

        config([
            'services.semar_betul.username' => 'test-user',
            'services.semar_betul.password' => 'test-secret',
            'services.semar_betul.base_url' => 'https://semar.test/tb/api',
        ]);
    }

    public function test_list_forwards_faskes_scope_and_default_status(): void
    {
        [$user] = $this->makeFaskesUser();

        Http::fake(function (ClientRequest $request) {
            if (str_ends_with($request->url(), '/kunjungan_bridge/jadwal_daftar')) {
                $data = $request->data();
                $this->assertSame('Faskes Tes', $data['faskes'] ?? null);
                $this->assertSame('semua', $data['status'] ?? null);

                return Http::response([
                    'status' => true,
                    'info' => 'ok',
                    'data' => [
                        ['id' => 3, 'name' => 'Budi Santoso', 'nik' => '3501', 'status' => 'terjadwal'],
                    ],
                    'meta' => ['status' => 'semua', 'total' => 1, 'page' => 1, 'per_page' => 20, 'total_pages' => 1],
                ]);
            }

            return Http::response(['status' => false, 'info' => 'tidak dipakai'], 500);
        });

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/mobile/v1/faskes/semar-jadwal')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Budi Santoso');
    }

    public function test_list_forwards_status_filter(): void
    {
        [$user] = $this->makeFaskesUser();

        Http::fake(function (ClientRequest $request) {
            $this->assertSame('terrealisasi', $request->data()['status'] ?? null);

            return Http::response([
                'status' => true,
                'info' => 'ok',
                'data' => [],
                'meta' => ['status' => 'terrealisasi', 'total' => 0, 'page' => 1, 'per_page' => 20, 'total_pages' => 0],
            ]);
        });

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/mobile/v1/faskes/semar-jadwal?status=terrealisasi')
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_admin_has_no_faskes_filter(): void
    {
        $user = User::factory()->create();
        $user->assignRole('Admin');

        Http::fake(function (ClientRequest $request) {
            $this->assertArrayNotHasKey('faskes', array_filter($request->data(), fn ($v) => $v !== ''));

            return Http::response([
                'status' => true,
                'info' => 'ok',
                'data' => [],
                'meta' => ['status' => 'terjadwal', 'total' => 0, 'page' => 1, 'per_page' => 20, 'total_pages' => 0],
            ]);
        });

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/mobile/v1/faskes/semar-jadwal')
            ->assertOk();
    }

    public function test_requires_faskes_access(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/mobile/v1/faskes/semar-jadwal')
            ->assertStatus(403);
    }

    public function test_detail_is_scoped_to_user_faskes(): void
    {
        [$user] = $this->makeFaskesUser();

        Http::fake([
            '*/kunjungan_bridge/jadwal_detail' => Http::response([
                'status' => true,
                'info' => 'ok',
                'data' => ['id' => 3, 'faskes' => 'Faskes Lain'],
            ]),
        ]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/mobile/v1/faskes/semar-jadwal/3')
            ->assertStatus(404);
    }

    public function test_detail_and_realisasi_are_forwarded(): void
    {
        [$user] = $this->makeFaskesUser();

        $seen = [];

        Http::fake(function (ClientRequest $request) use (&$seen) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            $seen[] = $path;

            return Http::response([
                'status' => true,
                'info' => 'ok',
                'data' => ['id' => 3, 'faskes' => 'Faskes Tes', 'status' => 'terrealisasi'],
            ]);
        });

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/mobile/v1/faskes/semar-jadwal/3')
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/mobile/v1/faskes/semar-jadwal/3/realisasi', [
                'status' => 'terrealisasi',
                'catatan' => 'Obat diambil langsung.',
                'rencana' => '2026-03-01',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertContains('/tb/api/kunjungan_bridge/jadwal_detail', $seen);
        $this->assertContains('/tb/api/kunjungan_bridge/jadwal_realisasi', $seen);
    }

    public function test_store_forwards_new_schedule_with_faskes_scope(): void
    {
        [$user] = $this->makeFaskesUser();

        Http::fake(function (ClientRequest $request) {
            if (str_ends_with($request->url(), '/kunjungan_bridge/jadwal_tambah')) {
                $data = $request->data();
                $this->assertSame('58497', $data['pasien'] ?? null);
                $this->assertSame(3, $data['pengambilan_ke'] ?? null);
                $this->assertSame('2026-02-10', $data['rencana'] ?? null);
                $this->assertSame('Faskes Tes', $data['faskes'] ?? null);

                return Http::response([
                    'status' => true,
                    'info' => 'ok',
                    'data' => ['id' => 9, 'status' => 'terjadwal', 'faskes' => 'Faskes Tes'],
                ]);
            }

            return Http::response(['status' => false, 'info' => 'tidak dipakai'], 500);
        });

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/mobile/v1/faskes/semar-jadwal', [
                'pasien' => '58497',
                'pengambilan_ke' => 3,
                'rencana' => '2026-02-10',
            ])
            ->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'terjadwal');
    }

    public function test_list_forwards_date_filters(): void
    {
        [$user] = $this->makeFaskesUser();

        Http::fake(function (ClientRequest $request) {
            $data = $request->data();
            $this->assertSame('2026-01-01', $data['dari'] ?? null);
            $this->assertSame('2026-01-31', $data['sampai'] ?? null);

            return Http::response([
                'status' => true,
                'info' => 'ok',
                'data' => [],
                'meta' => ['status' => 'semua', 'total' => 0, 'page' => 1, 'per_page' => 20, 'total_pages' => 0],
            ]);
        });

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/mobile/v1/faskes/semar-jadwal?dari=2026-01-01&sampai=2026-01-31')
            ->assertOk();
    }

    public function test_realisasi_requires_rencana_for_terrealisasi(): void
    {
        [$user] = $this->makeFaskesUser();

        Http::fake([
            '*/kunjungan_bridge/jadwal_detail' => Http::response([
                'status' => true,
                'info' => 'ok',
                'data' => ['id' => 3, 'faskes' => 'Faskes Tes', 'pengambilan_ke' => 2],
            ]),
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/mobile/v1/faskes/semar-jadwal/3/realisasi', [
                'status' => 'terrealisasi',
            ])
            ->assertStatus(422);
    }

    public function test_realisasi_forwards_rencana_for_terrealisasi(): void
    {
        [$user] = $this->makeFaskesUser();

        Http::fake(function (ClientRequest $request) {
            if (str_ends_with($request->url(), '/kunjungan_bridge/jadwal_realisasi')) {
                $this->assertSame('2026-03-01', $request->data()['rencana'] ?? null);

                return Http::response([
                    'status' => true,
                    'info' => 'ok',
                    'data' => ['id' => 3, 'status' => 'terrealisasi', 'next_pengambilan_ke' => 3],
                ]);
            }

            return Http::response([
                'status' => true,
                'info' => 'ok',
                'data' => ['id' => 3, 'faskes' => 'Faskes Tes', 'pengambilan_ke' => 2],
            ]);
        });

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/mobile/v1/faskes/semar-jadwal/3/realisasi', [
                'status' => 'terrealisasi',
                'rencana' => '2026-03-01',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_realisasi_pindah_forwards_faskes_tujuan_and_rencana(): void
    {
        [$user] = $this->makeFaskesUser();

        Http::fake(function (ClientRequest $request) {
            if (str_ends_with($request->url(), '/kunjungan_bridge/jadwal_realisasi')) {
                $data = $request->data();
                $this->assertSame('pindah', $data['status'] ?? null);
                $this->assertSame('3374010', $data['faskes_tujuan'] ?? null);
                $this->assertSame('2026-04-01', $data['rencana'] ?? null);
                $this->assertSame('2026-03-20', $data['realisasi'] ?? null);

                return Http::response([
                    'status' => true,
                    'info' => 'ok',
                    'data' => ['id' => 3, 'status' => 'pindah', 'faskes_tujuan' => '3374010'],
                ]);
            }

            return Http::response([
                'status' => true,
                'info' => 'ok',
                'data' => ['id' => 3, 'faskes' => 'Faskes Tes', 'pengambilan_ke' => 2],
            ]);
        });

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/mobile/v1/faskes/semar-jadwal/3/realisasi', [
                'status' => 'pindah',
                'faskes_tujuan' => '3374010',
                'realisasi' => '2026-03-20',
                'rencana' => '2026-04-01',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_realisasi_pindah_requires_faskes_tujuan(): void
    {
        [$user] = $this->makeFaskesUser();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/mobile/v1/faskes/semar-jadwal/3/realisasi', [
                'status' => 'pindah',
            ])
            ->assertStatus(422);
    }

    public function test_faskes_options_are_bridged_from_semar(): void
    {
        [$user] = $this->makeFaskesUser();

        Http::fake(function (ClientRequest $request) {
            if (str_ends_with($request->url(), '/kunjungan_bridge/faskes_daftar')) {
                return Http::response([
                    'status' => true,
                    'info' => 'ok',
                    'data' => [
                        ['kode' => '3374010', 'name' => 'Puskesmas Semarang Tengah', 'jenis' => '2'],
                        ['kode' => 'xxx', 'name' => 'Luar Kota', 'jenis' => '1'],
                    ],
                ]);
            }

            return Http::response(['status' => false, 'info' => 'tidak dipakai'], 500);
        });

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/mobile/v1/faskes/semar-jadwal/faskes')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.kode', '3374010')
            ->assertJsonPath('data.1.is_outside_city', true);
    }

    private function makeFaskesUser(): array
    {
        $faskes = Faskes::query()->create(['name' => 'Faskes Tes']);

        $user = User::factory()->create(['faskes_id' => $faskes->id]);
        $user->assignRole('Faskes');

        return [$user, $faskes];
    }
}
