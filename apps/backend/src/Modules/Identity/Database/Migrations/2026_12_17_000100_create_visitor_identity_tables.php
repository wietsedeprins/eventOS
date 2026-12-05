<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Visitor identity (Visitor App). Visitors are global, separate from organizer `users`:
 * their tokens can never reach the organizer or admin boundary (see EnsureUserIsActive).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('visitors', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('locale', 5)->default('nl');
            $table->string('status', 32)->default('active');
            $table->timestamp('last_login_at')->nullable();
            $table->timestamps();
        });

        Schema::create('visitor_password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        // One row per app installation that signed in. Access and refresh tokens are bound to it.
        Schema::create('visitor_devices', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('visitor_id')->constrained('visitors')->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('platform', 16); // ios | android | other
            $table->string('app_version', 32)->nullable();
            $table->text('public_key')->nullable(); // offline payment QR (later sprint)
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['visitor_id', 'revoked_at']);
        });

        // Rotating refresh tokens: only a SHA-256 hash is stored. Re-using a rotated token
        // revokes the whole device (token theft detection).
        Schema::create('visitor_refresh_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('visitor_device_id')->constrained('visitor_devices')->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('rotated_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('visitor_refresh_tokens');
        Schema::dropIfExists('visitor_devices');
        Schema::dropIfExists('visitor_password_reset_tokens');
        Schema::dropIfExists('visitors');
    }
};
