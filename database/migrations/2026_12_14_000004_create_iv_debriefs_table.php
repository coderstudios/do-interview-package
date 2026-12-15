<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The feedback on one session. The report is personal: it goes when the session goes.
        Schema::create('iv_debriefs', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('session_id')->unique()->constrained('iv_sessions')->cascadeOnDelete();
            // pending, ready, too_short or failed.
            $table->string('status', 16)->index();
            // A short code for a failure, such as "refused". Never the provider's words.
            $table->string('detail', 64)->nullable();
            $table->json('report')->nullable();
            // When a worker last took this debrief on, and how many times one has. A worker that
            // dies leaves a start time that goes stale, and the scheduled command tries again.
            $table->timestamp('started_at')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('iv_debriefs');
    }
};
