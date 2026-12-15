<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What research found on the web about one organisation and role, for one kind of
        // interview. No CV or advert goes into research, so a pack is shared: everyone who asks
        // about the same job gets it until it expires.
        Schema::create('iv_research_packs', function (Blueprint $table) {
            $table->id();
            // A hash of the organisation, the role and the scenario, evened out for case and
            // spacing. The words a person typed are not stored here.
            $table->char('key', 64);
            $table->string('scenario');
            // The ResearchPack, as JSON: facts with their sources, the format, typical questions.
            $table->json('pack');
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->index(['key', 'expires_at']);
            $table->index('expires_at');
        });

        Schema::table('iv_interviews', function (Blueprint $table) {
            // The pack this interview's questions were written with, so its sources can be shown.
            $table->foreignId('research_pack_id')->nullable()->constrained('iv_research_packs')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('iv_interviews', function (Blueprint $table) {
            $table->dropConstrainedForeignId('research_pack_id');
        });

        Schema::dropIfExists('iv_research_packs');
    }
};
