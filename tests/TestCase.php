<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Fortify\Features;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Dipanggil setelah aplikasi di-boot tetapi SEBELUM RefreshDatabase
     * menjalankan migrate:fresh. Pemeriksaan harus di sini, bukan di setUp(),
     * karena setUp() milik framework sudah menjalankan trait database lebih
     * dulu -- kalau dicek di sana, database aplikasi sudah terlanjur kosong.
     */
    protected function setUpTraits()
    {
        $this->guardAgainstNonTestDatabase();

        return parent::setUpTraits();
    }

    /**
     * Pastikan tes tidak pernah berjalan di database aplikasi hanya karena
     * koneksi test belum di-override (kejadian ini pernah menghapus data
     * rotansemar).
     */
    private function guardAgainstNonTestDatabase(): void
    {
        $connection = (string) config('database.default');
        $driver = (string) config("database.connections.{$connection}.driver");
        $database = (string) config("database.connections.{$connection}.database");

        $isInMemorySqlite = $driver === 'sqlite' && $database === ':memory:';
        $looksLikeTestDatabase = str_contains(strtolower($database), 'test');

        if ($isInMemorySqlite || $looksLikeTestDatabase) {
            return;
        }

        throw new RuntimeException(
            'Test dibatalkan: database "'.$database.'" bukan database test. '
            .'RefreshDatabase akan menghapus seluruh isinya. '
            .'Gunakan DB_CONNECTION=sqlite dan DB_DATABASE=:memory: (lihat phpunit.xml).'
        );
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
