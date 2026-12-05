<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sprint 8: register of sync anomalies (docs/OFFLINE-PROTOCOL.md §8.4).
 *
 *  kind = quarantine  a record the cloud could not accept (bad signature, unknown allocation,
 *                     reused tx, …). Kept verbatim as evidence, never booked. Resolved only by a
 *                     person: dismiss (with a note) or reprocess (the record goes through the
 *                     normal sync checks again).
 *  kind = review      a stored offline transaction that carries review flags (chain gap, clock
 *                     skew, staff not allowed, late record, …); acknowledged with a note.
 *
 * Deduplicated on (local_server_id, fingerprint): the same record resent counts occurrences.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('edge_sync_anomalies', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('event_id');
            $table->unsignedBigInteger('local_server_id');
            $table->string('kind', 16);                          // quarantine | review
            $table->string('code', 40);
            $table->char('fingerprint', 64);
            $table->uuid('tx')->nullable();                      // as claimed by the record
            $table->unsignedBigInteger('offline_transaction_id')->nullable();
            $table->uuid('batch_uuid')->nullable();              // last batch it arrived in
            $table->unsignedBigInteger('server_seq')->nullable();
            $table->unsignedBigInteger('device_seq')->nullable();
            $table->unsignedBigInteger('amount')->nullable();    // claimed, not booked
            $table->uuid('allocation_uuid')->nullable();
            $table->uuid('wallet_uuid')->nullable();
            $table->uuid('device_uuid')->nullable();
            $table->mediumText('record')->nullable();            // the record exactly as received
            $table->json('flags')->nullable();
            $table->unsignedInteger('occurrences')->default(1);
            $table->timestamp('first_seen_at', 6);
            $table->timestamp('last_seen_at', 6);
            $table->string('status', 16)->default('open');       // open | resolved
            $table->string('resolution', 16)->nullable();        // dismissed | reprocessed | acknowledged
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('resolution_note', 500)->nullable();
            $table->timestamps();

            $table->unique(['local_server_id', 'fingerprint']);
            $table->index(['event_id', 'status', 'kind']);
            $table->index(['allocation_uuid']);
            $table->foreign(['organization_id', 'event_id'])->references(['organization_id', 'id'])->on('events')->restrictOnDelete();
            $table->foreign(['organization_id', 'local_server_id'])->references(['organization_id', 'id'])->on('local_servers')->restrictOnDelete();
            $table->foreign(['organization_id', 'offline_transaction_id'], 'edge_anomaly_tx_fk')->references(['organization_id', 'id'])->on('offline_transactions')->restrictOnDelete();
        });

        // A record that arrives after records with a higher server_seq (it filled a gap).
        Schema::table('offline_transactions', function (Blueprint $table) {
            $table->boolean('late')->default(false)->after('flags');
            $table->index(['pos_device_id', 'device_seq']);
        });

        Schema::table('edge_sync_batches', function (Blueprint $table) {
            $table->json('summary')->nullable()->after('results');   // counts per status
        });
    }

    public function down(): void
    {
        Schema::table('edge_sync_batches', fn (Blueprint $table) => $table->dropColumn('summary'));
        Schema::table('offline_transactions', function (Blueprint $table) {
            $table->dropIndex(['pos_device_id', 'device_seq']);
            $table->dropColumn('late');
        });
        Schema::dropIfExists('edge_sync_anomalies');
    }
};
