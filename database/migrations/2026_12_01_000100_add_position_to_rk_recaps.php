<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The PJ may write several paraphrases for one RK in a week or month, each with its own target, satuan and capaian
 * (asked 2026-12-01). Every paraphrase saved so far becomes entry 1, so nothing moves.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rk_recaps', function (Blueprint $table) {
            $table->unsignedSmallInteger('position')->default(1)->after('period_start');
        });
        Schema::table('rk_recaps', function (Blueprint $table) {
            $table->dropUnique('rk_recaps_period_unique');
            $table->unique(['team_id', 'performance_plan_id', 'period_type', 'period_start', 'position'], 'rk_recaps_period_position_unique');
        });
    }

    public function down(): void
    {
        // Only entry 1 fits the old key; later entries go with the column.
        DB::table('rk_recaps')->where('position', '>', 1)->delete();
        Schema::table('rk_recaps', function (Blueprint $table) {
            $table->dropUnique('rk_recaps_period_position_unique');
            $table->unique(['team_id', 'performance_plan_id', 'period_type', 'period_start'], 'rk_recaps_period_unique');
        });
        Schema::table('rk_recaps', function (Blueprint $table) {
            $table->dropColumn('position');
        });
    }
};
