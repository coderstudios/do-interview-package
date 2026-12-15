<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('iv_sessions', function (Blueprint $table) {
            // A ULID, because the id appears in addresses.
            $table->ulid('id')->primary();
            // The host's user id as a string, so any key type fits. Null for a guest.
            $table->string('user_id')->nullable()->index();
            // A guest's session belongs to their browser session: a hash of a token kept there.
            $table->string('guest_key', 64)->nullable()->index();
            $table->string('scenario');
            $table->string('provider');
            $table->string('provider_session_id')->nullable()->index();
            $table->string('profile');
            $table->unsignedInteger('seconds_allowed');
            $table->timestamp('started_at');
            $table->timestamp('must_end_by');
            $table->timestamp('ended_at')->nullable();
            $table->string('end_reason', 32)->nullable();
            $table->unsignedInteger('seconds_used')->nullable();
            // When the server knew the provider's own session was closed. A row can be ended
            // (the page said so) while this is still null, and the server then closes it itself.
            $table->timestamp('provider_closed_at')->nullable();
            // Whatever the host needs to tie the session to its own records, such as a credit entry.
            $table->string('host_reference')->nullable()->index();
            $table->timestamps();

            // Finding the sessions that are still open and past their deadline.
            $table->index(['ended_at', 'must_end_by']);
            $table->index(['provider_closed_at', 'must_end_by']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('iv_sessions');
    }
};
