<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('iv_transcript_turns', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('session_id')->constrained('iv_sessions')->cascadeOnDelete();
            // The turn's place in the conversation, counted by the page from 0. Posting a number
            // again replaces that turn.
            $table->unsignedInteger('seq');
            $table->string('speaker', 16);
            $table->text('text');
            // Milliseconds from the start of the session, as the provider reports them.
            $table->unsignedInteger('start_ms')->nullable();
            $table->unsignedInteger('end_ms')->nullable();
            $table->timestamps();

            $table->unique(['session_id', 'seq']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('iv_transcript_turns');
    }
};
