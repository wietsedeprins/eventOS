<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('organization_id')->nullable();
            $table->string('actor_type', 32); // user | system
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->uuid('actor_uuid')->nullable();
            $table->string('action', 96);
            $table->string('subject_type', 64)->nullable();
            $table->uuid('subject_uuid')->nullable();
            $table->json('metadata')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->string('request_id', 64)->nullable();
            $table->timestamp('created_at', 6)->useCurrent();

            $table->index(['organization_id', 'id']);
            $table->index(['actor_user_id', 'id']);
            $table->index(['subject_type', 'subject_uuid']);
            $table->index('action');
        });

        // Append-only: the database itself refuses UPDATE and DELETE on audit records.
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER audit_logs_no_update BEFORE UPDATE ON audit_logs
                FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs is append-only'
            SQL);
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER audit_logs_no_delete BEFORE DELETE ON audit_logs
                FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs is append-only'
            SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};
