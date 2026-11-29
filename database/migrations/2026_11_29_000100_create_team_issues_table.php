<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The monthly problem log of a team (kendala). The PJ writes it; the quarter's analysis reads it.
        Schema::create('team_issues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->text('issue');
            $table->text('solution')->nullable();
            $table->text('follow_up')->nullable();
            $table->string('pic')->nullable();
            $table->date('deadline')->nullable();
            $table->string('status', 20)->default('open');
            $table->string('evidence_url', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('employees')->nullOnDelete();
            $table->timestamps();

            $table->index(['team_id', 'year', 'month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('team_issues');
    }
};
