<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table): void {
            $table->string('address_line')->nullable()->after('venue');
            $table->string('postal_code', 16)->nullable()->after('address_line');
            $table->string('city', 120)->nullable()->after('postal_code');
            $table->char('country', 2)->nullable()->after('city');
            $table->decimal('latitude', 9, 6)->nullable()->after('country');
            $table->decimal('longitude', 9, 6)->nullable()->after('latitude');
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table): void {
            $table->dropColumn(['address_line', 'postal_code', 'city', 'country', 'latitude', 'longitude']);
        });
    }
};
