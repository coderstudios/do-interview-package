<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The questions for one interview. A brief written from a CV is personal, so it goes when
        // the interview goes. One brief per interview: trying again reuses it.
        Schema::create('iv_briefs', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('interview_id')->unique()->constrained('iv_interviews')->cascadeOnDelete();
            // The InterviewBrief, as JSON, and the version of that shape.
            $table->json('brief');
            $table->unsignedSmallInteger('version');
            // generated (written by a model) or fallback (the scenario's own questions).
            $table->string('source', 16);
            // Why it was the fallback: a short code such as "invalid" or "refused".
            $table->string('detail', 64)->nullable();
            $table->timestamps();
        });

        Schema::table('iv_interviews', function (Blueprint $table) {
            // When a worker last took on writing the brief, and how many times one has. A worker
            // that dies leaves a time that goes stale, and the scheduled command takes over.
            $table->timestamp('preparing_at')->nullable();
            $table->unsignedTinyInteger('prepare_attempts')->default(0);
            // A short code for a failure, such as "no_scenario".
            $table->string('detail', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('iv_interviews', function (Blueprint $table) {
            $table->dropColumn(['preparing_at', 'prepare_attempts', 'detail']);
        });

        Schema::dropIfExists('iv_briefs');
    }
};
