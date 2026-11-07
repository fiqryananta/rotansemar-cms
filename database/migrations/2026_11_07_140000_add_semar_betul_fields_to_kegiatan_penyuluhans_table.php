<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kegiatan_penyuluhans', function (Blueprint $table) {
            if (!Schema::hasColumn('kegiatan_penyuluhans', 'kecamatan_id')) {
                $table->foreignId('kecamatan_id')->nullable()->after('id')
                    ->constrained('kecamatans')->nullOnDelete();
            }

            if (!Schema::hasColumn('kegiatan_penyuluhans', 'kelurahan_id')) {
                $table->foreignId('kelurahan_id')->nullable()->after('kecamatan_id')
                    ->constrained('kelurahans')->nullOnDelete();
            }

            if (!Schema::hasColumn('kegiatan_penyuluhans', 'pasien_id')) {
                $table->foreignId('pasien_id')->nullable()->after('kelurahan_id')
                    ->constrained('pasiens')->nullOnDelete();
            }

            if (!Schema::hasColumn('kegiatan_penyuluhans', 'jabatan')) {
                $table->string('jabatan')->nullable()->after('tanggal_kegiatan');
            }

            if (!Schema::hasColumn('kegiatan_penyuluhans', 'materi')) {
                $table->string('materi')->nullable()->after('jabatan');
            }

            if (!Schema::hasColumn('kegiatan_penyuluhans', 'media_penyuluhan')) {
                $table->string('media_penyuluhan')->nullable()->after('materi');
            }

            if (!Schema::hasColumn('kegiatan_penyuluhans', 'lingkup')) {
                $table->string('lingkup')->nullable()->after('sasaran');
            }
        });
    }

    public function down(): void
    {
        Schema::table('kegiatan_penyuluhans', function (Blueprint $table) {
            $table->dropForeign(['kecamatan_id']);
            $table->dropForeign(['kelurahan_id']);
            $table->dropForeign(['pasien_id']);
            $table->dropColumn(['kecamatan_id', 'kelurahan_id', 'pasien_id', 'jabatan', 'materi', 'media_penyuluhan', 'lingkup']);
        });
    }
};
