<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Structured white-label branding per organization (docs/MULTI-TENANCY.md §3).
 * Only validated values: no free HTML, CSS or SVG.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organization_brandings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->unique()->constrained('organizations')->cascadeOnDelete();
            $table->string('display_name', 120)->nullable();
            $table->char('primary_color', 7)->default('#4F46E5');
            $table->char('accent_color', 7)->default('#0EA5E9');
            $table->string('logo_path')->nullable();
            $table->timestamp('logo_updated_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_brandings');
    }
};
