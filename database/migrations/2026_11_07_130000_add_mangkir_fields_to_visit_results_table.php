<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('visit_results', function (Blueprint $table) {
            if (!Schema::hasColumn('visit_results', 'mangkir_visit_type')) {
                $table->string('mangkir_visit_type')->nullable()->after('general_condition');
            }

            if (!Schema::hasColumn('visit_results', 'mangkir_date')) {
                $table->date('mangkir_date')->nullable()->after('mangkir_visit_type');
            }

            if (!Schema::hasColumn('visit_results', 'information_date')) {
                $table->date('information_date')->nullable()->after('mangkir_date');
            }

            if (!Schema::hasColumn('visit_results', 'collection_method')) {
                $table->string('collection_method')->nullable()->after('information_date');
            }

            if (!Schema::hasColumn('visit_results', 'mangkir_cause')) {
                $table->string('mangkir_cause')->nullable()->after('collection_method');
            }

            if (!Schema::hasColumn('visit_results', 'conclusion')) {
                $table->string('conclusion')->nullable()->after('mangkir_cause');
            }
        });
    }

    public function down(): void
    {
        Schema::table('visit_results', function (Blueprint $table) {
            $table->dropColumn([
                'mangkir_visit_type',
                'mangkir_date',
                'information_date',
                'collection_method',
                'mangkir_cause',
                'conclusion',
            ]);
        });
    }
};
