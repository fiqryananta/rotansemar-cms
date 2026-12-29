<?php

namespace Tests\Feature;

use App\Services\SemarBetulService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SemarBetulServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config([
            'services.semar_betul.username' => 'test-user',
            'services.semar_betul.password' => 'test-secret',
            'services.semar_betul.base_url' => 'https://semar.test/tb/api',
        ]);
    }

    private function fakeYear(array $pages): void
    {
        Http::fake(function ($request) use ($pages) {
            $page = (int) ($request->data()['page'] ?? 1);

            return Http::response([
                'status' => true,
                'info' => 'ok',
                'data' => $pages[$page - 1] ?? [],
                'meta' => [
                    'page' => $page,
                    'total_pages' => count($pages),
                    'has_next' => $page < count($pages),
                ],
            ]);
        });
    }

    private function patientRow(string $code, string $name, string $nik): array
    {
        return [
            'pasien' => $code,
            'tb_03' => '3374-2026-0'.$code,
            'no_cm' => 'CM-0'.$code,
            'name' => $name,
            'nik' => "'".$nik,
            'gender' => 'L',
            'tgl_kunjungan' => '2026-01-02',
        ];
    }

    public function test_patients_are_cached_per_page_and_merged(): void
    {
        $this->fakeYear([
            [$this->patientRow('1', 'Budi Santoso', '3501010101010002')],
            [$this->patientRow('2', 'Siti Aminah', '3501010101010003')],
        ]);

        $patients = app(SemarBetulService::class)->patients(2026);

        $this->assertInstanceOf(Collection::class, $patients);
        $this->assertSame(['Budi Santoso', 'Siti Aminah'], $patients->pluck('name')->all());

        // Cache disimpan per halaman + satu meta kecil, bukan satu blob raksasa.
        $this->assertIsArray(Cache::get('semar-betul:kunjungan:v6:page:2026:1'));
        $this->assertIsArray(Cache::get('semar-betul:kunjungan:v6:page:2026:2'));
        $this->assertSame(2, Cache::get('semar-betul:kunjungan:v6:meta:2026')['total_pages']);
    }

    public function test_second_call_uses_cache_without_hitting_api(): void
    {
        $this->fakeYear([
            [$this->patientRow('1', 'Budi Santoso', '3501010101010002')],
            [$this->patientRow('2', 'Siti Aminah', '3501010101010003')],
        ]);

        $service = app(SemarBetulService::class);
        $service->patients(2026);

        // Bersihkan fake: kalau masih ada HTTP call, test akan gagal.
        Http::fake(['*' => Http::response(['status' => false], 500)]);

        $patients = $service->patients(2026);

        $this->assertSame(['Budi Santoso', 'Siti Aminah'], $patients->pluck('name')->all());
    }

    public function test_find_patient_works_and_deduplicates_visits(): void
    {
        $this->fakeYear([
            [
                $this->patientRow('1', 'Budi Santoso', '3501010101010002'),
                $this->patientRow('2', 'Siti Aminah', '3501010101010003'),
            ],
            [
                $this->patientRow('1', 'Budi Santoso', '3501010101010002'),
            ],
        ]);

        $service = app(SemarBetulService::class);
        $patients = $service->patients(2026);

        $this->assertCount(2, $patients);
        $this->assertSame(2, collect($patients)->firstWhere('semar_pasien_code', '1')['visit_count']);

        $patient = $service->findPatient(2026, '2');
        $this->assertIsArray($patient);
        $this->assertSame('Siti Aminah', $patient['name']);
    }

    public function test_nik_with_leading_quote_is_cleaned_and_complete(): void
    {
        $this->fakeYear([[$this->patientRow('58497', 'Budi Santoso', '3501010101010002')]]);

        $patient = app(SemarBetulService::class)->patients(2026)->first();

        $this->assertSame('3501010101010002', $patient['nik']);
        $this->assertTrue($patient['nik_complete']);
        $this->assertSame('CM-058497', $patient['no_cm']);
        $this->assertSame('3374-2026-058497', $patient['tb_03']);
    }

    public function test_cache_write_failure_does_not_break_patients(): void
    {
        // Meniru max_allowed_packet: backend cache melempar saat put.
        Cache::shouldReceive('get')->andReturn(null);
        Cache::shouldReceive('forget')->andReturn(true);
        Cache::shouldReceive('put')->andThrow(new \RuntimeException('1153 Got a packet bigger than max_allowed_packet'));

        $this->fakeYear([[$this->patientRow('1', 'Budi Santoso', '3501010101010002')]]);

        $patients = app(SemarBetulService::class)->patients(2026);

        $this->assertSame('Budi Santoso', $patients->first()['name']);
    }
}
