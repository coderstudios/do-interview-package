<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every AI call, failed ones too. No content: this table is what a cost report reads.
        Schema::create('iv_provider_runs', function (Blueprint $table) {
            $table->id();
            $table->string('stage', 16);
            $table->string('profile');
            $table->string('driver', 32);
            $table->string('model', 96)->nullable();
            $table->string('status', 16);
            // A short code for why: a provider's error type, a refusal's category, how a session ended.
            $table->string('detail', 64)->nullable();
            $table->unsignedTinyInteger('attempts')->default(1);
            $table->unsignedInteger('duration_ms')->nullable();
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            // An estimate from the list prices in config, in millionths of the currency unit.
            $table->unsignedBigInteger('estimated_cost_micros')->nullable();
            $table->char('currency', 3)->nullable();
            // What the call was for. The row stays, unlinked, when the session is deleted.
            $table->foreignUlid('session_id')->nullable()->constrained('iv_sessions')->nullOnDelete();
            $table->ulid('interview_id')->nullable()->index();
            $table->timestamps();

            $table->index(['stage', 'created_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('iv_provider_runs');
    }
};
