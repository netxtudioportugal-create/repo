<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Record times become final in the database itself, not only in the app
 * (App\Models\Concerns\ServerRecordTimes). An UPDATE that changes them is
 * refused, whoever runs it: the app, a console command or SQL typed into the
 * database console.
 *
 * - created_at never changes, on every audit table below.
 * - On ip_clearances, once voided_at is set the void is final: voided_at,
 *   void_reason and voided_by_name never change. voided_by may only become
 *   NULL, which is what the database does when the staff account is removed
 *   (staff:remove); the name stays.
 *
 * Inserts are not touched, and nothing existing is changed. Removing a staff
 * account still works (user_id / decided_by become NULL).
 *
 * A correction for a real reason must be its own migration that disables the
 * trigger for that one statement and writes a history entry (who, when, why).
 *
 * Postgres (staging, production, CI) and SQLite (local, tests). On SQLite a
 * later column change rebuilds the table and drops its triggers: such a
 * migration must re-create them. Postgres keeps them.
 */
return new class extends Migration
{
    private const TABLES = [
        'item_status_changes', 'item_versions', 'ip_clearances', 'fairness_reviews',
        'ip_review_exports', 'responses', 'item_source_revisions',
    ];

    public function up(): void
    {
        match (DB::connection()->getDriverName()) {
            'pgsql' => $this->upPostgres(),
            'sqlite' => $this->upSqlite(),
            default => null,
        };
    }

    public function down(): void
    {
        $pgsql = DB::connection()->getDriverName() === 'pgsql';
        if (! $pgsql && DB::connection()->getDriverName() !== 'sqlite') {
            return;
        }
        foreach (self::TABLES as $table) {
            DB::unprepared($pgsql ? "drop trigger if exists {$table}_created_at_final on {$table}" : "drop trigger if exists {$table}_created_at_final");
        }
        DB::unprepared($pgsql ? 'drop trigger if exists ip_clearances_void_final on ip_clearances' : 'drop trigger if exists ip_clearances_void_final');
        if ($pgsql) {
            DB::unprepared('drop function if exists record_created_at_final(); drop function if exists ip_clearance_void_final();');
        }
    }

    private function upPostgres(): void
    {
        DB::unprepared(<<<'SQL'
            create or replace function record_created_at_final() returns trigger language plpgsql as $$
            begin
                if new.created_at is distinct from old.created_at then
                    raise exception '% %: the record time cannot be changed', tg_table_name, old.id
                        using errcode = 'check_violation';
                end if;
                return new;
            end $$;

            create or replace function ip_clearance_void_final() returns trigger language plpgsql as $$
            begin
                if old.voided_at is not null and (
                    new.voided_at is distinct from old.voided_at
                    or new.void_reason is distinct from old.void_reason
                    or new.voided_by_name is distinct from old.voided_by_name
                    or (new.voided_by is distinct from old.voided_by and new.voided_by is not null)
                ) then
                    raise exception 'ip_clearances %: the void is final and cannot be changed', old.id
                        using errcode = 'check_violation';
                end if;
                return new;
            end $$;
            SQL);

        foreach (self::TABLES as $table) {
            DB::unprepared("create trigger {$table}_created_at_final before update on {$table} for each row execute function record_created_at_final()");
        }
        DB::unprepared('create trigger ip_clearances_void_final before update on ip_clearances for each row execute function ip_clearance_void_final()');
    }

    private function upSqlite(): void
    {
        foreach (self::TABLES as $table) {
            DB::unprepared(<<<SQL
                create trigger {$table}_created_at_final before update of created_at on {$table}
                for each row when new.created_at is not old.created_at
                begin select raise(abort, '{$table}: the record time cannot be changed'); end
                SQL);
        }
        DB::unprepared(<<<'SQL'
            create trigger ip_clearances_void_final before update on ip_clearances
            for each row when old.voided_at is not null and (
                new.voided_at is not old.voided_at
                or new.void_reason is not old.void_reason
                or new.voided_by_name is not old.voided_by_name
                or (new.voided_by is not old.voided_by and new.voided_by is not null)
            )
            begin select raise(abort, 'ip_clearances: the void is final and cannot be changed'); end
            SQL);
    }
};
