<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sprint 4 wallet model:
 *  - wallet_accounts  : the sub-accounts of a wallet (available, offline_reserved) with their
 *                       balance projection. Replaces wallet_balances. Written by LedgerService only.
 *  - wallet_ledger    : append-only sub-ledger per wallet (one row per wallet posting, with the
 *                       running balance), for statements and fast balance checks.
 *  - purchases        : sales paid with a wallet (source of the sale journal entries).
 *  - wallet_reservations: offline budgets moved from available to offline_reserved.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wallet_accounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('wallet_id');
            $table->string('type', 24);                       // available | offline_reserved
            $table->unsignedBigInteger('ledger_account_id')->nullable();
            $table->bigInteger('balance')->default(0);        // integer euro cents
            $table->unsignedInteger('version')->default(0);
            $table->unsignedBigInteger('last_journal_entry_id')->nullable();
            $table->timestamp('updated_at', 6)->nullable();

            $table->unique(['wallet_id', 'type']);
            $table->unique(['organization_id', 'id']);
            $table->foreign(['organization_id', 'wallet_id'])->references(['organization_id', 'id'])->on('wallets')->cascadeOnDelete();
            $table->foreign(['organization_id', 'ledger_account_id'])->references(['organization_id', 'id'])->on('ledger_accounts')->restrictOnDelete();
        });

        Schema::create('wallet_ledger', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('wallet_id');
            $table->unsignedBigInteger('wallet_account_id');
            $table->unsignedBigInteger('journal_entry_id');
            $table->unsignedBigInteger('ledger_posting_id')->unique();
            $table->string('entry_type', 32);
            $table->bigInteger('amount');                     // signed: + credit to the visitor, - debit
            $table->bigInteger('balance_after');
            $table->timestamp('occurred_at', 6);
            $table->timestamp('created_at', 6)->useCurrent();

            $table->index(['wallet_id', 'id']);
            $table->foreign(['organization_id', 'wallet_id'])->references(['organization_id', 'id'])->on('wallets')->restrictOnDelete();
            $table->foreign(['organization_id', 'wallet_account_id'])->references(['organization_id', 'id'])->on('wallet_accounts')->restrictOnDelete();
            $table->foreign(['organization_id', 'journal_entry_id'])->references(['organization_id', 'id'])->on('journal_entries')->restrictOnDelete();
        });

        Schema::create('purchases', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('event_id');
            $table->unsignedBigInteger('wallet_id');
            $table->unsignedBigInteger('amount');             // gross, incl. VAT and deposits
            $table->unsignedBigInteger('vat_amount');
            $table->unsignedBigInteger('deposit_amount');
            $table->unsignedBigInteger('refunded_amount')->default(0);
            $table->char('currency', 3);
            $table->json('lines');
            $table->string('status', 24)->default('completed'); // completed | partially_refunded | refunded
            $table->string('idempotency_key', 64);
            $table->string('point_of_sale', 80)->nullable();
            $table->unsignedBigInteger('journal_entry_id');
            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'idempotency_key']);
            $table->unique(['organization_id', 'id']);
            $table->index(['event_id', 'id']);
            $table->index(['wallet_id', 'id']);
            $table->foreign(['organization_id', 'event_id'])->references(['organization_id', 'id'])->on('events')->restrictOnDelete();
            $table->foreign(['organization_id', 'wallet_id'])->references(['organization_id', 'id'])->on('wallets')->restrictOnDelete();
            $table->foreign(['organization_id', 'journal_entry_id'])->references(['organization_id', 'id'])->on('journal_entries')->restrictOnDelete();
        });

        Schema::create('wallet_reservations', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('wallet_id');
            $table->string('purpose', 24)->default('offline_budget');
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('consumed_amount')->default(0); // settled offline spending (later sprint)
            $table->string('status', 16)->default('active');           // active | released | expired | settled
            $table->foreignId('visitor_device_id')->nullable()->constrained('visitor_devices')->nullOnDelete();
            $table->string('idempotency_key', 64);
            $table->timestamp('expires_at');
            $table->unsignedBigInteger('journal_entry_id');
            $table->unsignedBigInteger('release_journal_entry_id')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->timestamps();

            $table->unique(['wallet_id', 'idempotency_key']);
            $table->index(['wallet_id', 'status']);
            $table->index(['status', 'expires_at']);
            $table->foreign(['organization_id', 'wallet_id'])->references(['organization_id', 'id'])->on('wallets')->restrictOnDelete();
            $table->foreign(['organization_id', 'journal_entry_id'])->references(['organization_id', 'id'])->on('journal_entries')->restrictOnDelete();
            $table->foreign(['organization_id', 'release_journal_entry_id'], 'wallet_reservations_release_entry_fk')->references(['organization_id', 'id'])->on('journal_entries')->restrictOnDelete();
        });

        Schema::table('topups', function (Blueprint $table) {
            $table->foreignId('created_by_user_id')->nullable()->after('journal_entry_id')->constrained('users')->nullOnDelete();
            $table->string('failure_reason', 64)->nullable()->after('status');
        });

        $this->migrateBalances();
        Schema::dropIfExists('wallet_balances');

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE wallet_accounts ADD CONSTRAINT wallet_accounts_not_negative CHECK (balance >= 0)');
            DB::statement("ALTER TABLE wallet_accounts ADD CONSTRAINT wallet_accounts_type CHECK (type IN ('available','offline_reserved'))");
            DB::statement('ALTER TABLE purchases ADD CONSTRAINT purchases_amount_positive CHECK (amount > 0 AND refunded_amount <= amount)');
            DB::statement('ALTER TABLE wallet_reservations ADD CONSTRAINT wallet_reservations_amount CHECK (amount > 0 AND consumed_amount <= amount)');
            DB::statement('ALTER TABLE topups ADD CONSTRAINT topups_amount_positive CHECK (amount > 0)');

            foreach (['UPDATE' => 'update', 'DELETE' => 'delete'] as $operation => $suffix) {
                DB::unprepared(<<<SQL
                    CREATE TRIGGER wallet_ledger_no_{$suffix} BEFORE {$operation} ON wallet_ledger
                    FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'wallet_ledger is append-only'
                SQL);
            }
        }
    }

    /** Existing wallets (Sprint 3): two accounts each, balances and sub-ledger rebuilt from the ledger. */
    private function migrateBalances(): void
    {
        if (! Schema::hasTable('wallet_balances')) {
            return;
        }

        foreach (DB::table('wallets')->orderBy('id')->get() as $wallet) {
            foreach (['available' => '2100', 'offline_reserved' => '2110'] as $type => $code) {
                $ledgerAccountId = DB::table('ledger_accounts')
                    ->where('organization_id', $wallet->organization_id)->where('wallet_id', $wallet->id)->where('code', $code)->value('id');

                $accountId = DB::table('wallet_accounts')->insertGetId([
                    'organization_id' => $wallet->organization_id, 'wallet_id' => $wallet->id, 'type' => $type,
                    'ledger_account_id' => $ledgerAccountId, 'updated_at' => now(),
                ]);

                if ($ledgerAccountId === null) {
                    continue;
                }

                $balance = 0;
                $version = 0;
                $last = null;
                $postings = DB::table('ledger_postings as p')->join('journal_entries as e', 'e.id', '=', 'p.journal_entry_id')
                    ->where('p.ledger_account_id', $ledgerAccountId)->orderBy('p.id')
                    ->select('p.id', 'p.direction', 'p.amount', 'e.id as entry_id', 'e.type', 'e.occurred_at')->get();
                foreach ($postings as $p) {
                    $delta = $p->direction === 'C' ? (int) $p->amount : -(int) $p->amount;
                    $balance += $delta;
                    $version++;
                    $last = $p->entry_id;
                    DB::table('wallet_ledger')->insert([
                        'organization_id' => $wallet->organization_id, 'wallet_id' => $wallet->id, 'wallet_account_id' => $accountId,
                        'journal_entry_id' => $p->entry_id, 'ledger_posting_id' => $p->id, 'entry_type' => $p->type,
                        'amount' => $delta, 'balance_after' => $balance, 'occurred_at' => $p->occurred_at,
                    ]);
                }
                DB::table('wallet_accounts')->where('id', $accountId)->update(['balance' => $balance, 'version' => $version, 'last_journal_entry_id' => $last]);
            }
        }
    }

    public function down(): void
    {
        Schema::create('wallet_balances', function (Blueprint $table) {
            $table->unsignedBigInteger('wallet_id')->primary();
            $table->unsignedBigInteger('organization_id');
            $table->bigInteger('balance')->default(0);
            $table->bigInteger('pending_offline')->default(0);
            $table->unsignedBigInteger('last_journal_entry_id')->nullable();
            $table->unsignedInteger('version')->default(0);
            $table->timestamp('updated_at', 6)->nullable();
            $table->foreign(['organization_id', 'wallet_id'])->references(['organization_id', 'id'])->on('wallets')->cascadeOnDelete();
        });
        DB::statement("INSERT INTO wallet_balances (wallet_id, organization_id, balance, pending_offline, version, updated_at)
            SELECT wallet_id, organization_id,
                   SUM(CASE WHEN type = 'available' THEN balance ELSE 0 END),
                   SUM(CASE WHEN type = 'offline_reserved' THEN balance ELSE 0 END),
                   SUM(version), MAX(updated_at)
            FROM wallet_accounts GROUP BY wallet_id, organization_id");

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE topups DROP CONSTRAINT topups_amount_positive');
        }
        Schema::table('topups', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_by_user_id');
            $table->dropColumn('failure_reason');
        });
        Schema::dropIfExists('wallet_reservations');
        Schema::dropIfExists('purchases');
        Schema::dropIfExists('wallet_ledger');
        Schema::dropIfExists('wallet_accounts');
    }
};
