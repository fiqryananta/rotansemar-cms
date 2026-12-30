<?php

namespace Tests\Feature\Api\Mobile\V1;

use App\Models\Faskes;
use App\Models\Puskesmas;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SemarVisitApiTest extends TestCase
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

    public function test_list_is_bridged_to_semar_betul(): void
    {
        [$user] = $this->makeWilkerUser();

        Http::fake(function (ClientRequest $request) {
            if (str_ends_with($request->url(), '/kunjungan_bridge/daftar')) {
                $this->assertSame('kasus', $request->data()['jenis']);
                $this->assertSame('Budi', $request->data()['search']);

                return Http::response([
                    'status' => true,
                    'info' => 'ok',
                    'data' => [
                        ['id' => 7, 'jenis' => 'kasus', 'name' => 'Budi Santoso', 'nik' => '3501'],
                    ],
                    'meta' => [
                        'page' => 1,
                        'total_pages' => 1,
                        'per_page' => 20,
                        'total' => 1,
                    ],
                ]);
            }

            return Http::response(['status' => false, 'info' => 'tidak dipakai'], 500);
        });

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/mobile/v1/wilker/semar-visits?jenis=kasus&search=Budi')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Budi Santoso')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.jenis', 'kasus');
    }

    public function test_list_rejects_unknown_jenis(): void
    {
        [$user] = $this->makeWilkerUser();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/mobile/v1/wilker/semar-visits?jenis=lainnya')
            ->assertStatus(422);
    }

    public function test_detail_and_options_are_bridged(): void
    {
        [$user] = $this->makeWilkerUser();

        Http::fake(function (ClientRequest $request) {
            if (str_ends_with($request->url(), '/kunjungan_bridge/detail')) {
                return Http::response([
                    'status' => true,
                    'info' => 'ok',
                    'data' => [
                        'id' => 9,
                        'jenis' => 'rumah',
                        'name' => 'Siti',
                        'puskesmas' => 'Puskesmas Tes',
                    ],
                ]);
            }

            if (str_ends_with($request->url(), '/kunjungan_bridge/opsi')) {
                return Http::response([
                    'status' => true,
                    'info' => 'ok',
                    'data' => ['mangkir' => [['kode' => '1', 'arti' => 'Pernah']]],
                ]);
            }

            return Http::response(['status' => false, 'info' => 'tidak dipakai'], 500);
        });

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/mobile/v1/wilker/semar-visits/rumah/9')
            ->assertOk()
            ->assertJsonPath('data.name', 'Siti');

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/mobile/v1/wilker/semar-visits/options?jenis=rumah')
            ->assertOk()
            ->assertJsonPath('data.mangkir.0.arti', 'Pernah');
    }

    public function test_store_update_and_delete_are_bridged(): void
    {
        [$user] = $this->makeWilkerUser();

        $seen = [];

        Http::fake(function (ClientRequest $request) use (&$seen) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            $seen[] = $request->method() . ' ' . $path;

            return Http::response([
                'status' => true,
                'info' => 'ok',
                'data' => ['id' => 15, 'jenis' => 'kasus', 'puskesmas' => 'Puskesmas Tes'],
            ], $request->method() === 'POST' ? 201 : 200);
        });

        $payload = [
            'jenis' => 'kasus',
            'pasien' => '58497',
            'tgl_kunjungan' => '2026-12-01',
            'status_investigasi' => 'terlaksana',
            'nama_resp' => 'Budi',
            'lat' => -6.98,
            'long' => 110.4,
        ];

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/mobile/v1/wilker/semar-visits', $payload)
            ->assertStatus(201)
            ->assertJsonPath('success', true);

        $this->actingAs($user, 'sanctum')
            ->patchJson('/api/mobile/v1/wilker/semar-visits/kasus/15', [
                'rtl' => 'Kunjungan ulang',
            ])
            ->assertOk();

        $this->actingAs($user, 'sanctum')
            ->deleteJson('/api/mobile/v1/wilker/semar-visits/kasus/15')
            ->assertOk();

        $this->assertContains('POST /tb/api/kunjungan_bridge/simpan', $seen);
        $this->assertContains('POST /tb/api/kunjungan_bridge/ubah', $seen);
        $this->assertContains('POST /tb/api/kunjungan_bridge/hapus', $seen);
    }

    public function test_wilker_scope_filters_by_puskesmas_name(): void
    {
        [$user] = $this->makeWilkerUser();

        Http::fake(function (ClientRequest $request) {
            $data = $request->data();
            $this->assertSame('Puskesmas Tes', $data['puskesmas'] ?? null);
            $this->assertArrayNotHasKey('faskes', $data);

            return $this->daftarResponse();
        });

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/mobile/v1/wilker/semar-visits?jenis=kasus&scope=wilker')
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_faskes_scope_filters_by_faskes_name(): void
    {
        [$user] = $this->makeFaskesUser();

        Http::fake(function (ClientRequest $request) {
            $data = $request->data();
            $this->assertSame('Faskes Tes', $data['faskes'] ?? null);
            $this->assertArrayNotHasKey('puskesmas', $data);

            return $this->daftarResponse();
        });

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/mobile/v1/wilker/semar-visits?jenis=kasus&scope=faskes')
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_admin_scope_has_no_filters(): void
    {
        $user = User::factory()->create();
        $user->assignRole('Admin');

        Http::fake(function (ClientRequest $request) {
            $data = $request->data();
            $this->assertArrayNotHasKey('faskes', $data);
            $this->assertArrayNotHasKey('puskesmas', $data);
            $this->assertArrayNotHasKey('kecamatan', $data);
            $this->assertArrayNotHasKey('kelurahan', $data);

            return $this->daftarResponse();
        });

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/mobile/v1/wilker/semar-visits?jenis=kasus&scope=wilker')
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_faskes_user_cannot_use_wilker_scope(): void
    {
        [$user] = $this->makeFaskesUser();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/mobile/v1/wilker/semar-visits?jenis=kasus&scope=wilker')
            ->assertStatus(403);
    }

    public function test_detail_is_rejected_when_outside_user_faskes(): void
    {
        [$user] = $this->makeFaskesUser();

        Http::fake([
            '*/kunjungan_bridge/detail' => Http::response([
                'status' => true,
                'info' => 'ok',
                'data' => ['id' => 5, 'jenis' => 'kasus', 'faskes' => 'Faskes Lain'],
            ]),
        ]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/mobile/v1/wilker/semar-visits/kasus/5?scope=faskes')
            ->assertStatus(404);
    }

    public function test_detail_is_allowed_when_inside_user_faskes(): void
    {
        [$user] = $this->makeFaskesUser();

        Http::fake([
            '*/kunjungan_bridge/detail' => Http::response([
                'status' => true,
                'info' => 'ok',
                'data' => ['id' => 5, 'jenis' => 'kasus', 'faskes' => 'Faskes Tes'],
            ]),
        ]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/mobile/v1/wilker/semar-visits/kasus/5?scope=faskes')
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_candidates_forward_jenis_search_and_scope(): void
    {
        [$user] = $this->makeWilkerUser();

        Http::fake(function (ClientRequest $request) {
            if (str_ends_with($request->url(), '/kunjungan_bridge/pasien_kandidat')) {
                $data = $request->data();
                $this->assertSame('kasus', $data['jenis'] ?? null);
                $this->assertSame('Budi', $data['search'] ?? null);
                $this->assertSame('Puskesmas Tes', $data['puskesmas'] ?? null);
                $this->assertSame('2026-01-01', $data['dari'] ?? null);
                $this->assertSame('2026-01-31', $data['sampai'] ?? null);

                return Http::response([
                    'status' => true,
                    'info' => 'ok',
                    'data' => [
                        [
                            'pasien' => '58497',
                            'name' => 'Budi Santoso',
                            'nik' => "'3501010101010002",
                            'age' => '45',
                            'gender' => 'l',
                            'faskes' => 'Faskes Tes',
                            'puskesmas' => 'Puskesmas Tes',
                            'kelurahan' => 'Kelurahan Tes',
                            'kecamatan' => 'Kecamatan Tes',
                            'address' => 'Jl. Tes',
                            'rencana' => null,
                            'pengambilan_ke' => null,
                        ],
                    ],
                    'meta' => ['total' => 1, 'page' => 1, 'per_page' => 20, 'total_pages' => 1],
                ]);
            }

            return Http::response(['status' => false, 'info' => 'tidak dipakai'], 500);
        });

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/mobile/v1/wilker/semar-visit-candidates?jenis=kasus&search=Budi&dari=2026-01-01&sampai=2026-01-31')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.semar_pasien_code', '58497')
            ->assertJsonPath('data.0.nik', '3501010101010002')
            ->assertJsonPath('data.0.nik_complete', true)
            ->assertJsonPath('data.0.has_ikas', false)
            ->assertJsonPath('meta.total', 1);
    }

    public function test_candidates_reject_unknown_jenis(): void
    {
        [$user] = $this->makeWilkerUser();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/mobile/v1/wilker/semar-visit-candidates?jenis=rumah')
            ->assertStatus(422);
    }

    public function test_requires_wilker_access(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/mobile/v1/wilker/semar-visits?jenis=kasus')
            ->assertStatus(403);
    }

    private function daftarResponse()
    {
        return Http::response([
            'status' => true,
            'info' => 'ok',
            'data' => [],
            'meta' => [
                'page' => 1,
                'total_pages' => 1,
                'per_page' => 20,
                'total' => 0,
            ],
        ]);
    }

    private function makeFaskesUser(): array
    {
        $faskes = Faskes::query()->create(['name' => 'Faskes Tes']);

        $user = User::factory()->create(['faskes_id' => $faskes->id]);
        $user->assignRole('Faskes');

        return [$user];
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
