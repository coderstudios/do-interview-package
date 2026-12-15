<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('iv_sessions', function (Blueprint $table) {
            // When the session's transcript and feedback were removed. The row itself stays: who,
            // when, how long and how it ended, which is what a host's own books are built on.
            $table->timestamp('content_deleted_at')->nullable()->after('provider_closed_at');

            // Finding the sessions that still hold content, and the ones due to lose it.
            $table->index(['content_deleted_at', 'ended_at']);
        });
    }

    public function down(): void
    {
        Schema::table('iv_sessions', function (Blueprint $table) {
            $table->dropIndex(['content_deleted_at', 'ended_at']);
            $table->dropColumn('content_deleted_at');
        });
    }
};
