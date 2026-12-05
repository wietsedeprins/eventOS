<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Wallets of visitors (tenant-bound, per event), their balance projection, media and top-ups. */
return new class extends Migration
{
    public function up(): void
    {
        // GDPR: an organizer only sees visitors who chose one of its events.
        Schema::create('visitor_tenant_consents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignId('visitor_id')->constrained('visitors')->cascadeOnDelete();
            $table->string('terms_version', 32);
            $table->boolean('marketing')->default(false);
            $table->timestamp('granted_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'visitor_id']);
        });

        Schema::create('wallets', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->unsignedBigInteger('event_id');
            $table->foreignId('visitor_id')->constrained('visitors')->restrictOnDelete();
            $table->char('currency', 3);
            $table->string('status', 16)->default('active'); // active | blocked | closed
            $table->string('blocked_reason', 160)->nullable();
            $table->timestamps();

            $table->unique(['event_id', 'visitor_id']);
            $table->unique(['organization_id', 'id']);
            $table->index(['visitor_id', 'id']);
            $table->foreign(['organization_id', 'event_id'])->references(['organization_id', 'id'])->on('events')->restrictOnDelete();
        });

        // Projection of the ledger (cache, always recomputable). Written by LedgerService only.
        Schema::create('wallet_balances', function (Blueprint $table) {
            $table->unsignedBigInteger('wallet_id')->primary();
            $table->unsignedBigInteger('organization_id');
            $table->bigInteger('balance')->default(0);          // account 2100: spendable
            $table->bigInteger('pending_offline')->default(0);  // account 2110: reserved for offline payments
            $table->unsignedBigInteger('last_journal_entry_id')->nullable();
            $table->unsignedInteger('version')->default(0);
            $table->timestamp('updated_at', 6)->nullable();

            $table->foreign(['organization_id', 'wallet_id'])->references(['organization_id', 'id'])->on('wallets')->cascadeOnDelete();
        });

        // Means of payment/identification linked to a wallet. For the personal QR code the
        // server keeps the secret encrypted (to verify rotating codes) and a hash for lookup.
        Schema::create('wallet_media', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('wallet_id');
            $table->string('type', 16);                   // qr | nfc_ntag | ...
            $table->char('identifier_hash', 64);
            $table->text('secret_encrypted')->nullable();
            $table->foreignId('visitor_device_id')->nullable()->constrained('visitor_devices')->nullOnDelete();
            $table->string('status', 16)->default('active'); // active | blocked | replaced
            $table->string('blocked_reason', 32)->nullable(); // lost | stolen | other
            $table->timestamp('linked_at');
            $table->timestamp('blocked_at')->nullable();
            $table->timestamp('replaced_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'type', 'identifier_hash']);
            $table->index(['wallet_id', 'type', 'status']);
            $table->foreign(['organization_id', 'wallet_id'])->references(['organization_id', 'id'])->on('wallets')->restrictOnDelete();
        });

        Schema::create('topups', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('wallet_id');
            $table->string('channel', 16);  // online | pos_cash | pos_card | admin
            $table->unsignedBigInteger('amount');
            $table->char('currency', 3);
            $table->string('status', 16);   // prepared | pending | succeeded | failed | cancelled | expired
            $table->string('idempotency_key', 64);
            $table->string('provider', 32)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->unsignedBigInteger('journal_entry_id')->nullable();
            $table->timestamps();

            $table->unique(['wallet_id', 'idempotency_key']);
            $table->index(['wallet_id', 'id']);
            $table->foreign(['organization_id', 'wallet_id'])->references(['organization_id', 'id'])->on('wallets')->restrictOnDelete();
            $table->foreign(['organization_id', 'journal_entry_id'])->references(['organization_id', 'id'])->on('journal_entries')->restrictOnDelete();
        });

        // Ledger sub-accounts of a wallet (2100.W, 2110.W) belong to the wallet's organization.
        Schema::table('ledger_accounts', function (Blueprint $table) {
            $table->foreign(['organization_id', 'wallet_id'])->references(['organization_id', 'id'])->on('wallets')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('ledger_accounts', function (Blueprint $table) {
            $table->dropForeign(['organization_id', 'wallet_id']);
        });
        Schema::dropIfExists('topups');
        Schema::dropIfExists('wallet_media');
        Schema::dropIfExists('wallet_balances');
        Schema::dropIfExists('wallets');
        Schema::dropIfExists('visitor_tenant_consents');
    }
};
