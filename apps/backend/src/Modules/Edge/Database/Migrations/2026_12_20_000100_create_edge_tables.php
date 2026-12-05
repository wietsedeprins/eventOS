<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sprint 6: EventOS Local Server and offline payments (docs/OFFLINE-PROTOCOL.md v2).
 *
 * Every row carries organization_id and uses composite foreign keys (organization_id, x_id),
 * so a local server, device or offline transaction can never point at another organization.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Per-event certificate authority: issues the local server's TLS certificate and the
        // POS devices' client certificates (mTLS on the event LAN).
        Schema::create('edge_site_authorities', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('event_id')->unique();
            $table->text('certificate_pem');
            $table->text('private_key_encrypted');
            $table->char('fingerprint', 64);
            $table->unsignedBigInteger('last_serial')->default(1);
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->unique(['organization_id', 'id']);
            $table->foreign(['organization_id', 'event_id'])->references(['organization_id', 'id'])->on('events')->restrictOnDelete();
        });

        Schema::create('offline_policies', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('event_id')->unique();
            $table->unsignedInteger('max_transaction_amount');
            $table->unsignedInteger('wallet_allocation_amount');
            $table->unsignedInteger('max_wallet_unsynced_amount');
            $table->unsignedInteger('max_terminal_unsynced_amount');
            $table->unsignedInteger('allocation_ttl_minutes');
            $table->unsignedInteger('max_offline_minutes');
            $table->unsignedInteger('clock_skew_seconds');
            $table->timestamps();

            $table->foreign(['organization_id', 'event_id'])->references(['organization_id', 'id'])->on('events')->cascadeOnDelete();
        });

        Schema::create('local_servers', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('event_id');
            $table->string('name', 80);
            $table->string('status', 16)->default('pending'); // pending | active | revoked
            $table->char('enrollment_code_hash', 64)->nullable()->unique();
            $table->timestamp('enrollment_expires_at')->nullable();
            $table->char('token_hash', 64)->nullable()->unique();
            $table->text('certificate_pem')->nullable();
            $table->char('certificate_fingerprint', 64)->nullable();
            $table->text('public_key_pem')->nullable();
            $table->json('hostnames')->nullable();
            $table->string('software_version', 32)->nullable();
            $table->unsignedBigInteger('last_server_seq')->default(0);
            $table->char('last_record_hash', 64)->nullable();
            $table->json('last_status')->nullable();
            $table->timestamp('enrolled_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('last_sync_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['event_id', 'name']);
            $table->unique(['organization_id', 'id']);
            $table->foreign(['organization_id', 'event_id'])->references(['organization_id', 'id'])->on('events')->restrictOnDelete();
        });

        Schema::create('pos_devices', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('event_id');
            $table->unsignedBigInteger('terminal_id');
            $table->unsignedBigInteger('local_server_id')->nullable(); // set on enrollment
            $table->string('name', 80);
            $table->string('status', 16)->default('pending'); // pending | active | revoked
            $table->char('enrollment_code_hash', 64)->nullable()->unique();
            $table->timestamp('enrollment_expires_at')->nullable();
            $table->text('certificate_pem')->nullable();
            $table->char('certificate_fingerprint', 64)->nullable()->unique();
            $table->text('public_key_pem')->nullable();
            $table->unsignedBigInteger('last_device_seq')->default(0);
            $table->char('last_record_hash', 64)->nullable();
            $table->timestamp('enrolled_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('revoked_at', 6)->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'id']);
            $table->index(['event_id', 'status']);
            $table->foreign(['organization_id', 'event_id'])->references(['organization_id', 'id'])->on('events')->restrictOnDelete();
            $table->foreign(['organization_id', 'terminal_id'])->references(['organization_id', 'id'])->on('terminals')->restrictOnDelete();
            $table->foreign(['organization_id', 'local_server_id'])->references(['organization_id', 'id'])->on('local_servers')->restrictOnDelete();
        });

        // Offline allocations are wallet reservations held by one local server.
        Schema::table('wallet_reservations', function (Blueprint $table) {
            $table->unsignedBigInteger('local_server_id')->nullable()->after('visitor_device_id');
            $table->unsignedInteger('transaction_count')->default(0)->after('consumed_amount');
            $table->timestamp('recall_requested_at')->nullable()->after('expires_at');

            $table->index(['local_server_id', 'status']);
            $table->unique(['organization_id', 'id'], 'wallet_reservations_org_id_unique');
            $table->foreign(['organization_id', 'local_server_id'], 'wallet_reservations_local_server_fk')->references(['organization_id', 'id'])->on('local_servers')->restrictOnDelete();
        });

        Schema::create('edge_allocation_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('local_server_id');
            $table->string('idempotency_key', 64);
            $table->json('allocation_uuids');
            $table->timestamps();

            $table->unique(['local_server_id', 'idempotency_key']);
            $table->foreign(['organization_id', 'local_server_id'])->references(['organization_id', 'id'])->on('local_servers')->cascadeOnDelete();
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->string('channel', 8)->default('online')->after('status'); // online | offline
        });

        Schema::create('edge_sync_batches', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('local_server_id');
            $table->char('request_hash', 64);
            $table->unsignedInteger('record_count');
            $table->json('results');
            $table->timestamps();

            $table->foreign(['organization_id', 'local_server_id'])->references(['organization_id', 'id'])->on('local_servers')->restrictOnDelete();
        });

        Schema::create('offline_transactions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();                     // tx uuid chosen by the POS device
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('event_id');
            $table->unsignedBigInteger('local_server_id');
            $table->unsignedBigInteger('pos_device_id');
            $table->unsignedBigInteger('terminal_id');
            $table->unsignedBigInteger('wallet_id');
            $table->unsignedBigInteger('wallet_reservation_id');
            $table->unsignedBigInteger('sale_id')->nullable();
            $table->uuid('batch_uuid');
            $table->unsignedBigInteger('device_seq');
            $table->unsignedBigInteger('server_seq');
            $table->unsignedBigInteger('amount');
            $table->string('status', 16);                       // accepted | conflict | written_off
            $table->string('conflict_code', 40)->nullable();
            $table->json('flags')->nullable();                  // review warnings on accepted records
            $table->char('record_hash', 64);                    // sha256 of the server payload (chain link)
            $table->text('device_payload');
            $table->string('device_signature', 200);
            $table->text('server_payload');
            $table->string('server_signature', 200);
            $table->timestamp('authorized_at', 6);
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('resolution_note', 500)->nullable();
            $table->timestamps();

            $table->unique(['local_server_id', 'server_seq']);
            $table->unique(['organization_id', 'id']);
            $table->index(['event_id', 'status']);
            $table->index(['wallet_reservation_id', 'status']);
            $table->foreign(['organization_id', 'event_id'])->references(['organization_id', 'id'])->on('events')->restrictOnDelete();
            $table->foreign(['organization_id', 'local_server_id'])->references(['organization_id', 'id'])->on('local_servers')->restrictOnDelete();
            $table->foreign(['organization_id', 'pos_device_id'])->references(['organization_id', 'id'])->on('pos_devices')->restrictOnDelete();
            $table->foreign(['organization_id', 'terminal_id'])->references(['organization_id', 'id'])->on('terminals')->restrictOnDelete();
            $table->foreign(['organization_id', 'wallet_id'])->references(['organization_id', 'id'])->on('wallets')->restrictOnDelete();
            $table->foreign(['organization_id', 'wallet_reservation_id'], 'offline_tx_reservation_fk')->references(['organization_id', 'id'])->on('wallet_reservations')->restrictOnDelete();
            $table->foreign(['organization_id', 'sale_id'])->references(['organization_id', 'id'])->on('sales')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('offline_transactions');
        Schema::dropIfExists('edge_sync_batches');
        Schema::table('sales', fn (Blueprint $table) => $table->dropColumn('channel'));
        Schema::dropIfExists('edge_allocation_requests');
        Schema::table('wallet_reservations', function (Blueprint $table) {
            $table->dropForeign('wallet_reservations_local_server_fk');
            $table->dropIndex(['local_server_id', 'status']);
            $table->dropUnique('wallet_reservations_org_id_unique');
            $table->dropColumn(['local_server_id', 'transaction_count', 'recall_requested_at']);
        });
        Schema::dropIfExists('pos_devices');
        Schema::dropIfExists('local_servers');
        Schema::dropIfExists('offline_policies');
        Schema::dropIfExists('edge_site_authorities');
    }
};
