<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * GDPR (docs/GDPR.md):
 *  - personal_data_access_logs: who looked at whose personal data, when and why (art. 5(2), 30, 32);
 *  - visitors.anonymized_at: an erased visitor stays as an anonymous row because wallets, payments
 *    and the ledger must be kept for the legal retention period (art. 17(3)(b)).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('personal_data_access_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->nullable()->constrained('organizations')->restrictOnDelete();
            $table->string('actor_type', 16);                 // user | visitor | system
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('subject_type', 16);               // visitor | user
            $table->uuid('subject_uuid')->nullable();        // null for a list view
            $table->string('action', 24);                     // view | list | export | erase
            $table->string('context', 120);                   // route name or command
            $table->unsignedInteger('records')->default(1);   // rows shown (lists)
            $table->string('ip', 45)->nullable();
            $table->timestamp('occurred_at', 6);

            $table->index(['subject_type', 'subject_uuid', 'occurred_at'], 'pdal_subject_index');
            $table->index(['organization_id', 'occurred_at'], 'pdal_organization_index');
            $table->index('occurred_at');
        });

        Schema::table('visitors', function (Blueprint $table): void {
            $table->timestamp('anonymized_at')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('visitors', fn (Blueprint $table) => $table->dropColumn('anonymized_at'));
        Schema::dropIfExists('personal_data_access_logs');
    }
};
