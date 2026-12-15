<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The monthly allowance gate's count: one row for each session a person has used in a
        // month. Only that gate writes here; a host with a gate of its own leaves it empty.
        Schema::create('iv_allowance_usage', function (Blueprint $table) {
            $table->id();
            $table->string('user_id');
            // The month the session was started in, as YYYY-MM in the app's timezone.
            $table->char('month', 7);
            // 1 up to the month's limit. With the unique key below, two sessions started at the
            // same instant cannot both take a person's last one.
            $table->unsignedSmallInteger('slot');
            // The session that used it. The row stays, unlinked, if the session row is deleted.
            $table->foreignUlid('session_id')->nullable()->unique()->constrained('iv_sessions')->nullOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'month', 'slot']);
            $table->index('month');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('iv_allowance_usage');
    }
};
