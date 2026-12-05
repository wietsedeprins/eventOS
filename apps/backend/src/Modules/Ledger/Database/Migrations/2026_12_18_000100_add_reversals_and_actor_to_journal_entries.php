<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Corrections are counter-entries (tegenboekingen): an entry may reverse exactly one earlier
 * entry, and every entry records who caused it (audit trail inside the ledger itself).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journal_entries', function (Blueprint $table) {
            $table->unsignedBigInteger('reverses_entry_id')->nullable()->after('source_uuid');
            $table->string('actor_type', 16)->nullable()->after('reverses_entry_id'); // user | visitor | system | provider
            $table->uuid('actor_uuid')->nullable()->after('actor_type');

            // An entry can be reversed at most once.
            $table->unique('reverses_entry_id');
            $table->foreign(['organization_id', 'reverses_entry_id'])->references(['organization_id', 'id'])->on('journal_entries')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('journal_entries', function (Blueprint $table) {
            $table->dropForeign(['organization_id', 'reverses_entry_id']);
            $table->dropUnique(['reverses_entry_id']);
            $table->dropColumn(['reverses_entry_id', 'actor_type', 'actor_uuid']);
        });
    }
};
