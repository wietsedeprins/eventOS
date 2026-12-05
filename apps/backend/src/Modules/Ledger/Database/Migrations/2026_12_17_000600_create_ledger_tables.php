<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Double-entry, append-only ledger (docs/FINANCIAL-ARCHITECTURE.md). Only LedgerService writes
 * here. Journal entries and postings can never be updated or deleted (database triggers).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ledger_accounts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->unsignedBigInteger('event_id')->nullable();
            $table->string('code', 16);                    // 1100, 2100, 2110, ...
            $table->unsignedBigInteger('wallet_id')->nullable(); // set for wallet sub-accounts
            $table->string('type', 16);                    // asset | liability | revenue | expense
            $table->char('normal_side', 1);                // D | C
            $table->char('currency', 3);
            // One account per (organization, event, code, wallet): NULLs folded into a key.
            $table->string('scope_key', 96);
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['organization_id', 'scope_key']);
            $table->unique(['organization_id', 'id']);
            $table->foreign(['organization_id', 'event_id'])->references(['organization_id', 'id'])->on('events')->restrictOnDelete();
        });

        Schema::create('journal_entries', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->unsignedBigInteger('event_id')->nullable();
            $table->string('type', 32);         // topup | sale | deposit_return | offline_reservation | ...
            $table->string('description', 160)->nullable();
            $table->string('source_type', 48);
            $table->uuid('source_uuid');
            $table->timestamp('occurred_at', 6);
            $table->char('prev_hash', 64)->nullable();
            $table->char('hash', 64);
            $table->timestamp('created_at', 6)->useCurrent();

            // The same business event can never be booked twice.
            $table->unique(['source_type', 'source_uuid']);
            $table->unique(['organization_id', 'id']);
            $table->index(['organization_id', 'event_id', 'id']);
            $table->foreign(['organization_id', 'event_id'])->references(['organization_id', 'id'])->on('events')->restrictOnDelete();
        });

        Schema::create('ledger_postings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('journal_entry_id');
            $table->unsignedBigInteger('ledger_account_id');
            $table->char('direction', 1); // D | C
            $table->unsignedBigInteger('amount');
            $table->char('currency', 3);

            $table->index(['ledger_account_id', 'id']);
            // Composite FKs: entry, account and posting always belong to the same organization.
            $table->foreign(['organization_id', 'journal_entry_id'])->references(['organization_id', 'id'])->on('journal_entries')->restrictOnDelete();
            $table->foreign(['organization_id', 'ledger_account_id'])->references(['organization_id', 'id'])->on('ledger_accounts')->restrictOnDelete();
        });

        // Head of the per-organization hash chain; locked while posting (serialization point).
        Schema::create('ledger_chain_heads', function (Blueprint $table) {
            $table->unsignedBigInteger('organization_id')->primary();
            $table->unsignedBigInteger('last_journal_entry_id')->nullable();
            $table->char('hash', 64)->nullable();
            $table->timestamp('updated_at', 6)->nullable();
            $table->foreign('organization_id')->references('id')->on('organizations')->restrictOnDelete();
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE ledger_postings ADD CONSTRAINT ledger_postings_amount_positive CHECK (amount > 0)');
            DB::statement("ALTER TABLE ledger_postings ADD CONSTRAINT ledger_postings_direction CHECK (direction IN ('D','C'))");

            foreach (['journal_entries', 'ledger_postings'] as $table) {
                foreach (['UPDATE' => 'update', 'DELETE' => 'delete'] as $operation => $suffix) {
                    DB::unprepared(<<<SQL
                        CREATE TRIGGER {$table}_no_{$suffix} BEFORE {$operation} ON {$table}
                        FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$table} is append-only'
                    SQL);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_chain_heads');
        Schema::dropIfExists('ledger_postings');
        Schema::dropIfExists('journal_entries');
        Schema::dropIfExists('ledger_accounts');
    }
};
