<?php

namespace Tests\Feature;

use App\Services\SemarBetulService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SemarBetulServiceTest extends TestCase
{
    public function test_patients_returns_collection_when_cache_contains_array(): void
    {
        Cache::put('semar-betul:kunjungan:v5:2026', [
            [
                'semar_pasien_code' => '58497',
                'name' => 'Budi Santoso',
                'nik' => '3501010101010002',
                'nik_complete' => true,
                'tgl_kunjungan' => '2026-01-02',
            ],
        ], 60);

        $patients = app(SemarBetulService::class)->patients(2026);

        $this->assertInstanceOf(Collection::class, $patients);
        $this->assertSame('Budi Santoso', $patients->first()['name']);
    }

    public function test_find_patient_works_with_cached_array(): void
    {
        Cache::put('semar-betul:kunjungan:v5:2026', [
            ['semar_pasien_code' => '58497', 'name' => 'Budi Santoso'],
        ], 60);

        $patient = app(SemarBetulService::class)->findPatient(2026, '58497');

        $this->assertIsArray($patient);
        $this->assertSame('Budi Santoso', $patient['name']);
    }

    public function test_nik_with_leading_quote_is_cleaned_and_complete(): void
    {
        Cache::flush();

        config([
            'services.semar_betul.username' => 'test-user',
            'services.semar_betul.password' => 'test-secret',
            'services.semar_betul.base_url' => 'https://semar.test/tb/api',
        ]);

        Http::fake([
            '*' => Http::response([
                'status' => true,
                'info' => 'ok',
                'data' => [
                    [
                        'pasien' => '58497',
                        'tb_03' => '3374-2026-0001',
                        'no_cm' => 'CM-0001',
                        'name' => 'Budi Santoso',
                        'nik' => "'3501010101010002",
                        'gender' => 'l',
                        'tgl_kunjungan' => '2026-01-02',
                    ],
                ],
                'meta' => ['total_pages' => 1, 'has_next' => false],
            ]),
        ]);

        $patient = app(SemarBetulService::class)->patients(2026)->first();

        $this->assertSame('3501010101010002', $patient['nik']);
        $this->assertTrue($patient['nik_complete']);
        $this->assertSame('CM-0001', $patient['no_cm']);
        $this->assertSame('3374-2026-0001', $patient['tb_03']);
    }
}
