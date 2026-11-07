<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('visit_results', function (Blueprint $table) {
            if (!Schema::hasColumn('visit_results', 'investigation_status')) {
                $table->string('investigation_status')->nullable()->after('follow_up');
            }

            if (!Schema::hasColumn('visit_results', 'respondent_name')) {
                $table->string('respondent_name')->nullable()->after('investigation_status');
            }

            if (!Schema::hasColumn('visit_results', 'respondent_relation')) {
                $table->string('respondent_relation')->nullable()->after('respondent_name');
            }
        });
    }

    public function down(): void
    {
        Schema::table('visit_results', function (Blueprint $table) {
            $table->dropColumn(['investigation_status', 'respondent_name', 'respondent_relation']);
        });
    }
};
