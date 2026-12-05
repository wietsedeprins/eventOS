<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kassa-PIN (Sprint 7). Staff sign in on a registered POS device with their name + PIN; the
 * local server verifies the PIN against the bcrypt hash in the signed edge config, so sign-in
 * keeps working without internet (docs/adr/0008-staff-sign-in-on-pos-devices.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('pos_pin_hash', 100)->nullable()->after('password');
            $table->timestamp('pos_pin_changed_at')->nullable()->after('pos_pin_hash');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['pos_pin_hash', 'pos_pin_changed_at']);
        });
    }
};
