<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Last successful run of periodic work (scheduler, back-up, reconciliation). The health report
 * turns a stale heartbeat into an alert: silent failure of a cron job is the classic way back-ups
 * stop without anyone noticing (docs/OPERATIONS.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operations_heartbeats', function (Blueprint $table): void {
            $table->string('name', 40)->primary();
            $table->timestamp('beat_at', 6);
            $table->json('details')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operations_heartbeats');
    }
};
