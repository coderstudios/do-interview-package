<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One interview a person asked for: what they pasted at intake, and where it has got to.
        // The three texts are personal. They are removed on a schedule (delete_after), and the
        // rest of the row stays as a bare record for the host's own books.
        Schema::create('iv_interviews', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('user_id')->index();
            $table->string('scenario');
            $table->string('organisation')->nullable();
            $table->string('role')->nullable();
            $table->text('advert')->nullable();
            $table->text('cv')->nullable();
            $table->text('worries')->nullable();
            $table->unsignedSmallInteger('minutes');
            // draft, preparing, ready or failed.
            $table->string('status', 16)->default('draft');
            // The person asked to keep it for longer. Off unless they tick the box.
            $table->boolean('saved')->default(false);
            $table->timestamp('delete_after')->nullable()->index();
            $table->timestamp('content_deleted_at')->nullable();
            $table->string('host_reference')->nullable();
            $table->timestamps();
        });

        // What a person agreed to, and when. The version names the wording they were shown.
        Schema::create('iv_consents', function (Blueprint $table) {
            $table->id();
            $table->string('user_id')->index();
            $table->foreignUlid('interview_id')->nullable()->constrained('iv_interviews')->nullOnDelete();
            $table->string('statement', 64);
            $table->string('version', 32);
            $table->timestamp('agreed_at');
            $table->timestamps();
        });

        Schema::table('iv_sessions', function (Blueprint $table) {
            // The interview a session belongs to. Empty for a session from a fixed scenario.
            $table->foreignUlid('interview_id')->nullable()->after('id')->constrained('iv_interviews')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('iv_sessions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('interview_id');
        });
        Schema::dropIfExists('iv_consents');
        Schema::dropIfExists('iv_interviews');
    }
};
