<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('visit_results', function (Blueprint $table) {
            if (!Schema::hasColumn('visit_results', 'visit_number')) {
                $table->unsignedInteger('visit_number')->nullable()->after('visit_date');
            }

            if (!Schema::hasColumn('visit_results', 'mangkir')) {
                $table->string('mangkir')->nullable()->after('visit_number');
            }

            if (!Schema::hasColumn('visit_results', 'general_condition')) {
                $table->string('general_condition')->nullable()->after('mangkir');
            }
        });
    }

    public function down(): void
    {
        Schema::table('visit_results', function (Blueprint $table) {
            $table->dropColumn(['visit_number', 'mangkir', 'general_condition']);
        });
    }
};
