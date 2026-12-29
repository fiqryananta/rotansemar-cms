<?php

namespace Tests\Feature;

use App\Services\SemarBetulService;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class SemarBetulServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.semar_betul.username' => 'test-user',
            'services.semar_betul.password' => 'test-secret',
            'services.semar_betul.base_url' => 'https://semar.test/tb/api',
        ]);
    }

    private function patientRow(string $code, string $name, string $nik): array
    {
        return [
            'pasien' => $code,
            'tb_03' => '3374-2026-0'.$code,
            'no_cm' => 'CM-0'.$code,
            'name' => $name,
            'nik' => $nik,
            'gender' => 'L',
            'tgl_kunjungan' => '2026-01-02',
            'visit_count' => 2,
        ];
    }

    public function test_paginate_calls_patient_endpoint_and_normalizes_rows(): void
    {
        Http::fake(function (ClientRequest $request) {
            $this->assertStringEndsWith('/kunjungan/pasien', $request->url());
            $this->assertSame(2026, $request->data()['tahun']);
            $this->assertSame(2, $request->data()['page']);
            $this->assertSame(10, $request->data()['per_page']);

            return Http::response([
                'status' => true,
                'info' => 'ok',
                'data' => [
                    [
                        'pasien' => '58497',
                        'tb_03' => '3374-2026-058497',
                        'no_cm' => 'CM-058497',
                        'name' => 'Budi Santoso',
                        'nik' => "'3501010101010002",
                        'gender' => 'L',
                        'puskesmas' => 'Puskesmas Bulu Lor',
                        'faskes' => 'RSUD',
                        'regency' => 'Tugu',
                        'village' => 'Banyumanik',
                        'address' => 'Jl. Contoh No. 1',
                        'tgl_kunjungan' => '2026-01-02',
                        'visit_count' => 3,
                    ],
                ],
                'meta' => [
                    'total' => 11,
                    'page' => 2,
                    'per_page' => 10,
                    'total_pages' => 2,
                    'has_next' => false,
                ],
            ]);
        });

        $result = app(SemarBetulService::class)->paginate(2026, [], 2, 10);

        $this->assertSame(11, $result['total']);
        $this->assertSame(2, $result['total_pages']);
        $this->assertFalse($result['has_next']);
        $this->assertCount(1, $result['data']);

        $patient = $result['data']->first();
        $this->assertSame('3501010101010002', $patient['nik']);
        $this->assertTrue($patient['nik_complete']);
        $this->assertSame('CM-058497', $patient['no_cm']);
        $this->assertSame('3374-2026-058497', $patient['tb_03']);
        $this->assertSame(3, $patient['visit_count']);
    }

    public function test_paginate_forwards_filters_to_api(): void
    {
        Http::fake(function (ClientRequest $request) {
            $data = $request->data();

            $this->assertSame('budi', $data['search']);
            $this->assertSame('Puskesmas Bulu Lor', $data['puskesmas']);
            $this->assertArrayNotHasKey('kecamatan', $data);

            return Http::response([
                'status' => true,
                'info' => 'ok',
                'data' => [],
                'meta' => ['total' => 0, 'page' => 1, 'per_page' => 10, 'total_pages' => 0, 'has_next' => false],
            ]);
        });

        $result = app(SemarBetulService::class)->paginate(2026, [
            'search' => 'budi',
            'puskesmas' => 'Puskesmas Bulu Lor',
            'kecamatan' => '',
        ]);

        $this->assertSame(0, $result['total']);
        $this->assertTrue($result['data']->isEmpty());
    }

    public function test_find_patient_filters_by_pasien_code_and_rejects_invalid_code(): void
    {
        Http::fake(function (ClientRequest $request) {
            $this->assertStringEndsWith('/kunjungan/pasien', $request->url());
            $this->assertSame('58497', $request->data()['pasien']);
            $this->assertSame(1, $request->data()['per_page']);

            return Http::response([
                'status' => true,
                'info' => 'ok',
                'data' => [$this->patientRow('58497', 'Budi Santoso', '3501010101010002')],
                'meta' => ['total' => 1, 'page' => 1, 'per_page' => 1, 'total_pages' => 1, 'has_next' => false],
            ]);
        });

        $service = app(SemarBetulService::class);

        $patient = $service->findPatient(2026, '58497');
        $this->assertIsArray($patient);
        $this->assertSame('Budi Santoso', $patient['name']);

        $this->assertNull($service->findPatient(2026, 'bukan-angka'));
    }

    public function test_range_fetches_only_needed_pages_and_slices_window(): void
    {
        Http::fake(function (ClientRequest $request) {
            $page = (int) $request->data()['page'];
            $perPage = (int) $request->data()['per_page'];
            $this->assertSame(13, $page);
            $this->assertSame(10, $perPage);

            $rows = [];
            for ($i = 0; $i < $perPage; $i++) {
                $index = ($page - 1) * $perPage + $i;
                $rows[] = $this->patientRow((string) (1000 + $index), 'Pasien '.$index, '350101010101'.str_pad((string) ($index % 10000), 4, '0', STR_PAD_LEFT));
            }

            return Http::response([
                'status' => true,
                'info' => 'ok',
                'data' => $rows,
                'meta' => ['total' => 250, 'page' => $page, 'per_page' => $perPage, 'total_pages' => 25, 'has_next' => true],
            ]);
        });

        $result = app(SemarBetulService::class)->range(2026, [], 120, 130);

        $this->assertSame(250, $result['total']);
        $this->assertCount(10, $result['data']);
        $this->assertSame('Pasien 120', $result['data']->first()['name']);
        $this->assertSame('Pasien 129', $result['data']->last()['name']);
    }

    public function test_match_niks_maps_matches_by_nik(): void
    {
        Http::fake(function (ClientRequest $request) {
            $this->assertStringEndsWith('/kunjungan/pasien_match', $request->url());
            $this->assertSame(['3501010101010002'], $request->data()['niks']);

            return Http::response([
                'status' => true,
                'info' => 'ok',
                'data' => [
                    [
                        'pasien' => '58497',
                        'nik' => '3501010101010002',
                        'no_cm' => 'CM-0001',
                        'tb_03' => '3374-2026-0001',
                        'name' => 'Budi Santoso',
                    ],
                ],
                'meta' => ['total' => 1],
            ]);
        });

        $matched = app(SemarBetulService::class)->matchNiks(2026, ['3501010101010002']);

        $this->assertTrue($matched->has('3501010101010002'));
        $this->assertSame('58497', $matched->get('3501010101010002')['semar_pasien_code']);
        $this->assertSame('CM-0001', $matched->get('3501010101010002')['no_cm']);
    }

    public function test_error_response_throws_runtime_exception(): void
    {
        Http::fake([
            '*' => Http::response(['status' => false, 'info' => 'server down'], 500),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Semar Betul menolak permintaan (HTTP 500).');

        app(SemarBetulService::class)->paginate(2026);
    }
}
