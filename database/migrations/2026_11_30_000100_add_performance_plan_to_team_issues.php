<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A kendala may name the RK it belongs to, so the monthly recap shows its permasalahan, solusi, RTL and batas waktu on that
 * RK's row, like the Rapat Bulanan sheet (asked 2026-11-30). Optional: a kendala without an RK stays a team-wide one, and
 * one whose RK is deleted keeps its text and loses only the link.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('team_issues', function (Blueprint $table) {
            $table->foreignId('performance_plan_id')->nullable()->after('team_id')->constrained('performance_plans')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('team_issues', function (Blueprint $table) {
            $table->dropConstrainedForeignId('performance_plan_id');
        });
    }
};
