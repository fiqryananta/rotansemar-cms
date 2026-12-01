<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pasien yang dibuat otomatis dari Semar Betul hanya membawa usia
     * (bukan tanggal lahir), jadi tanggal lahir dibiarkan kosong alih-alih
     * diisi tanggal perkiraan.
     */
    public function up(): void
    {
        Schema::table('pasiens', function (Blueprint $table) {
            $table->date('birth_date')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Sengaja tidak dikembalikan menjadi NOT NULL.
    }
};
