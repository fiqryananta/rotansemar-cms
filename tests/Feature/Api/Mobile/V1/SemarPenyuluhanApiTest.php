<?php

namespace Tests\Feature\Api\Mobile\V1;

use App\Models\Faskes;
use App\Models\Puskesmas;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SemarPenyuluhanApiTest extends TestCase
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

    public function test_default_range_uses_wib_today_and_shows_old_data(): void
    {
        [$user] = $this->makeWilkerUser();

        Http::fake(function (ClientRequest $request) {
            if (str_ends_with($request->url(), '/penyuluhan')) {
                $data = $request->data();

                $this->assertSame('2015-01-01', $data['dari']);
                $this->assertSame(now('Asia/Jakarta')->format('Y-m-d'), $data['sampai']);

                return Http::response([
                    'status' => true,
                    'info' => 'ok',
                    'data' => [
                        ['id_penyuluhan' => 1, 'tanggal' => '2026-01-05', 'jam' => '09:00', 'pelaksana' => 'Petugas', 'alamat' => 'Balai', 'jumlah' => 10],
                    ],
                    'meta' => ['total' => 1, 'page' => 1, 'per_page' => 10, 'total_pages' => 1, 'jumlah' => 1],
                ]);
            }

            return Http::response(['status' => false, 'info' => 'tidak dipakai'], 500);
        });

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/mobile/v1/semar/penyuluhan')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.pelaksana', 'Petugas');
    }

    public function test_explicit_dates_are_forwarded(): void
    {
        [$user] = $this->makeWilkerUser();

        Http::fake(function (ClientRequest $request) {
            $data = $request->data();
            $this->assertSame('2026-02-01', $data['dari']);
            $this->assertSame('2026-02-28', $data['sampai']);

            return Http::response([
                'status' => true,
                'info' => 'ok',
                'data' => [],
                'meta' => ['total' => 0, 'page' => 1, 'per_page' => 10, 'total_pages' => 0, 'jumlah' => 0],
            ]);
        });

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/mobile/v1/semar/penyuluhan?dari=2026-02-01&sampai=2026-02-28')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_photo_paths_are_converted_to_public_urls(): void
    {
        [$user] = $this->makeWilkerUser();

        Http::fake([
            '*' => Http::response([
                'status' => true,
                'info' => 'ok',
                'data' => [
                    [
                        'id_penyuluhan' => 2,
                        'tanggal' => '2026-01-06',
                        'jam' => '10:00',
                        'pelaksana' => 'Petugas',
                        'alamat' => 'Balai',
                        'jumlah' => 5,
                        'foto' => '/var/www/html/tb/uploads/penyuluhan/a.jpg',
                    ],
                    [
                        'id_penyuluhan' => 3,
                        'tanggal' => '2026-01-07',
                        'jam' => '11:00',
                        'pelaksana' => 'Petugas',
                        'alamat' => 'Balai',
                        'jumlah' => 6,
                        'foto' => 'https://cdn.example.com/b.jpg',
                    ],
                    [
                        'id_penyuluhan' => 4,
                        'tanggal' => '2026-01-08',
                        'jam' => '12:00',
                        'pelaksana' => 'Petugas',
                        'alamat' => 'Balai',
                        'jumlah' => 7,
                        'foto' => '',
                    ],
                ],
                'meta' => ['total' => 3, 'page' => 1, 'per_page' => 10, 'total_pages' => 1, 'jumlah' => 3],
            ]),
        ]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/mobile/v1/semar/penyuluhan')
            ->assertOk()
            ->assertJsonPath('data.0.foto', 'https://semar.test/tb/uploads/penyuluhan/a.jpg')
            ->assertJsonPath('data.1.foto', 'https://cdn.example.com/b.jpg')
            ->assertJsonPath('data.2.foto', null);
    }

    public function test_update_and_delete_are_bridged(): void
    {
        [$user] = $this->makeWilkerUser();

        $seen = [];

        Http::fake(function (ClientRequest $request) use (&$seen) {
            $seen[] = parse_url($request->url(), PHP_URL_PATH);

            return Http::response([
                'status' => true,
                'info' => 'ok',
                'data' => ['id_penyuluhan' => 11],
            ]);
        });

        $payload = [
            'tanggal' => '2026-01-10',
            'jam' => '09:00',
            'pelaksana' => 'Petugas',
            'jabatan' => 'J1',
            'materi' => 'M1',
            'media' => 'Media Cetak',
            'alamat' => 'Balai',
            'kelurahan' => 'K1',
            'sasaran' => 'S1',
            'jumlah' => 10,
            'lingkup' => 'L1',
            'deskripsi' => 'Deskripsi',
            'cp' => '08123456789',
        ];

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/mobile/v1/semar/penyuluhan/11', $payload)
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->actingAs($user, 'sanctum')
            ->deleteJson('/api/mobile/v1/semar/penyuluhan/11')
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertContains('/tb/api/penyuluhan/ubah', $seen);
        $this->assertContains('/tb/api/penyuluhan/hapus', $seen);
    }

    public function test_pasien_is_forwarded_on_create_and_update(): void
    {
        [$user] = $this->makeWilkerUser();

        $seen = [];

        Http::fake(function (ClientRequest $request) use (&$seen) {
            $seen[] = $request->data();

            return Http::response([
                'status' => true,
                'info' => 'ok',
                'data' => ['id_penyuluhan' => 12],
            ]);
        });

        $payload = [
            'tanggal' => '2026-01-10',
            'jam' => '09:00',
            'pelaksana' => 'Petugas',
            'jabatan' => 'J1',
            'materi' => 'M1',
            'media' => 'Media Cetak',
            'alamat' => 'Balai',
            'kelurahan' => 'K1',
            'sasaran' => 'S1',
            'jumlah' => 10,
            'lingkup' => 'L1',
            'deskripsi' => 'Deskripsi',
            'cp' => '08123456789',
            'pasien' => '58497',
        ];

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/mobile/v1/semar/penyuluhan', $payload)
            ->assertStatus(201)
            ->assertJsonPath('success', true);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/mobile/v1/semar/penyuluhan/12', $payload)
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSame('58497', $seen[0]['pasien'] ?? null);
        $this->assertSame('58497', $seen[1]['pasien'] ?? null);
    }

    public function test_requires_wilker_access(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/mobile/v1/semar/penyuluhan')
            ->assertStatus(403);
    }

    private function makeWilkerUser(): array
    {
        $faskes = Faskes::query()->create(['name' => 'Faskes Tes']);
        $puskesmas = Puskesmas::query()->create(['name' => 'Puskesmas Tes']);

        $user = User::factory()->create([
            'faskes_id' => $faskes->id,
            'puskesmas_id' => $puskesmas->id,
        ]);
        $user->assignRole('Puskesmas');

        return [$user];
    }
}
