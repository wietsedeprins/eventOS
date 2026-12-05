<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sprint 8: register of reconciliation differences (docs/FINANCIAL-ARCHITECTURE.md).
 *
 * Every reconciliation run registers what it found; nothing is ever corrected automatically.
 * A difference is open until a person resolves it with a note (explained, or corrected through
 * an auditable flow whose reference is recorded). The fingerprint includes the expected and
 * actual values: when the numbers change, it is a new difference.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_discrepancies', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->unsignedBigInteger('event_id')->nullable();
            $table->string('check_code', 40);
            $table->string('reference', 160)->nullable();
            $table->string('expected', 64)->nullable();
            $table->string('actual', 64)->nullable();
            $table->string('note', 255)->nullable();
            $table->bigInteger('difference')->nullable();          // actual − expected when both are amounts
            $table->char('fingerprint', 64);
            $table->string('status', 16)->default('open');         // open | resolved
            $table->unsignedInteger('occurrences')->default(1);
            $table->unsignedBigInteger('first_reconciliation_id');
            $table->unsignedBigInteger('last_reconciliation_id');
            $table->timestamp('first_detected_at', 6);
            $table->timestamp('last_detected_at', 6);
            $table->timestamp('cleared_at', 6)->nullable();        // a later run no longer found it
            $table->string('resolution', 16)->nullable();          // explained | corrected
            $table->string('correction_reference', 120)->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('resolution_note', 1000)->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'fingerprint']);
            $table->index(['organization_id', 'status']);
            $table->index(['event_id', 'status']);
            $table->foreign(['organization_id', 'event_id'])->references(['organization_id', 'id'])->on('events')->restrictOnDelete();
            $table->foreign('first_reconciliation_id')->references('id')->on('financial_reconciliations')->restrictOnDelete();
            $table->foreign('last_reconciliation_id')->references('id')->on('financial_reconciliations')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_discrepancies');
    }
};
