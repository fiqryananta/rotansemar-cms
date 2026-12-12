<?php

namespace App\Services\Concerns;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Membangun HTTP client untuk API Semar Betul.
 *
 * Verifikasi sertifikat SSL dimatikan saat APP_ENV bukan production. Server
 * Semar Betul memakai sertifikat yang tidak selalu bisa diverifikasi dari
 * lingkungan lokal/staging, dan hambatan itu tidak seharusnya menahan
 * pengembangan. Produksi tetap memverifikasi.
 */
trait BuildsSemarBetulRequest
{
    protected function semarBetulRequest(): PendingRequest
    {
        $config = config('services.semar_betul');
        $username = (string) ($config['username'] ?? '');
        $password = (string) ($config['password'] ?? '');

        if ($username === '' || $password === '') {
            throw new RuntimeException('Kredensial Semar Betul belum dikonfigurasi.');
        }

        $request = Http::withBasicAuth($username, $password)
            ->acceptJson()
            ->timeout((int) ($config['timeout'] ?? 30));

        if (! app()->isProduction()) {
            $request = $request->withoutVerifying();
        }

        return $request;
    }
}
