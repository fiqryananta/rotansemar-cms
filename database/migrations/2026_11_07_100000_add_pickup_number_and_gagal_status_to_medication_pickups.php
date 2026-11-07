<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('medication_pickups', 'pickup_number')) {
            Schema::table('medication_pickups', function (Blueprint $table) {
                $table->unsignedInteger('pickup_number')->nullable()->after('scheduled_date');
            });
        }

        // Backfill pickup_number per pasien based on schedule order.
        $counters = [];

        DB::table('medication_pickups')
            ->select(['id', 'pasien_id'])
            ->orderBy('pasien_id')
            ->orderBy('scheduled_date')
            ->orderBy('id')
            ->get()
            ->each(function ($row) use (&$counters) {
                $counters[$row->pasien_id] = ($counters[$row->pasien_id] ?? 0) + 1;

                DB::table('medication_pickups')
                    ->where('id', $row->id)
                    ->update(['pickup_number' => $counters[$row->pasien_id]]);
            });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE medication_pickups MODIFY COLUMN status ENUM('menunggu', 'terrealisasi', 'pindah', 'putus_obat', 'meninggal', 'obat_terakhir', 'gagal') NULL");
        }

        // Status pengobatan "selesai" sudah dipakai API mobile untuk pasien
        // meninggal/obat terakhir/gagal, jadi pastikan enum-nya menerima nilai ini.
        if (Schema::hasColumn('pasiens', 'treatment_status')) {
            Schema::table('pasiens', function (Blueprint $table) {
                $table->enum('treatment_status', ['terlaksana', 'belum', 'selesai'])->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('pasiens', 'treatment_status')) {
            DB::table('pasiens')
                ->where('treatment_status', 'selesai')
                ->update(['treatment_status' => 'terlaksana']);

            Schema::table('pasiens', function (Blueprint $table) {
                $table->enum('treatment_status', ['terlaksana', 'belum'])->nullable()->change();
            });
        }

        if (DB::getDriverName() === 'mysql') {
            DB::table('medication_pickups')
                ->where('status', 'gagal')
                ->update(['status' => 'putus_obat']);

            DB::statement("ALTER TABLE medication_pickups MODIFY COLUMN status ENUM('menunggu', 'terrealisasi', 'pindah', 'putus_obat', 'meninggal', 'obat_terakhir') NULL");
        }

        Schema::table('medication_pickups', function (Blueprint $table) {
            if (Schema::hasColumn('medication_pickups', 'pickup_number')) {
                $table->dropColumn('pickup_number');
            }
        });
    }
};
