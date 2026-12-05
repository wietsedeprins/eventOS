<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sprint 11 (docs/GDPR.md §3): audit records stay append-only, with one exception for data
 * minimisation. After the retention period the IP address and user agent may be set to NULL;
 * every other column must stay exactly as it was, and nothing can be deleted. The database
 * enforces this, not the application.
 */
return new class extends Migration
{
    private const COLUMNS = ['id', 'uuid', 'organization_id', 'actor_type', 'actor_user_id', 'actor_uuid', 'action', 'subject_type', 'subject_uuid', 'metadata', 'request_id', 'created_at'];

    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }
        $unchanged = implode(' AND ', array_map(fn (string $c) => "NEW.`{$c}` <=> OLD.`{$c}`", self::COLUMNS));

        DB::unprepared('DROP TRIGGER IF EXISTS audit_logs_no_update');
        DB::unprepared(<<<SQL
            CREATE TRIGGER audit_logs_no_update BEFORE UPDATE ON audit_logs
            FOR EACH ROW BEGIN
                IF NOT (NEW.ip IS NULL AND NEW.user_agent IS NULL AND {$unchanged}) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs is append-only';
                END IF;
            END
        SQL);
    }

    public function down(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }
        DB::unprepared('DROP TRIGGER IF EXISTS audit_logs_no_update');
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER audit_logs_no_update BEFORE UPDATE ON audit_logs
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs is append-only'
        SQL);
    }
};
