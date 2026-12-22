<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Deactivate = remove access, keep the account and its history.
     *
     * users.deactivated_at: set while the account has no access (no sign-in,
     * no action, from the screen or a command). Null: active. Existing
     * accounts stay active.
     *
     * staff_access_changes: every deactivation and reactivation, with the
     * account's e-mail and name at the time, the reason, who did it and when.
     * Final in the database: no update, no delete; user_id and done_by may
     * only become NULL when an account is removed (staff:remove).
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('deactivated_at')->nullable()->after('role');
        });

        Schema::create('staff_access_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('user_email');
            $table->string('user_name');
            $table->string('action', 20);                    // deactivated | reactivated
            $table->string('reason', 500);
            $table->foreignId('done_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('done_by_name');
            $table->timestamp('created_at')->useCurrent();
        });

        match (DB::connection()->getDriverName()) {
            'pgsql' => DB::unprepared(<<<'SQL'
                create or replace function staff_access_change_final() returns trigger language plpgsql as $$
                begin
                    if tg_op = 'DELETE' then
                        raise exception 'staff_access_changes %: an access change cannot be deleted', old.id
                            using errcode = 'check_violation';
                    end if;
                    if new.user_email is distinct from old.user_email
                        or new.user_name is distinct from old.user_name
                        or new.action is distinct from old.action
                        or new.reason is distinct from old.reason
                        or new.done_by_name is distinct from old.done_by_name
                        or new.created_at is distinct from old.created_at
                        or (new.user_id is distinct from old.user_id and new.user_id is not null)
                        or (new.done_by is distinct from old.done_by and new.done_by is not null) then
                        raise exception 'staff_access_changes %: an access change cannot be changed', old.id
                            using errcode = 'check_violation';
                    end if;
                    return new;
                end $$;
                create trigger staff_access_changes_final before update or delete on staff_access_changes
                    for each row execute function staff_access_change_final();
                SQL),
            'sqlite' => $this->upSqlite(),
            default => null,
        };
    }

    private function upSqlite(): void
    {
        DB::unprepared(<<<'SQL'
            create trigger staff_access_changes_no_change before update on staff_access_changes
            for each row when new.user_email is not old.user_email
                or new.user_name is not old.user_name
                or new.action is not old.action
                or new.reason is not old.reason
                or new.done_by_name is not old.done_by_name
                or new.created_at is not old.created_at
                or (new.user_id is not old.user_id and new.user_id is not null)
                or (new.done_by is not old.done_by and new.done_by is not null)
            begin select raise(abort, 'staff_access_changes: an access change cannot be changed'); end
            SQL);
        DB::unprepared(<<<'SQL'
            create trigger staff_access_changes_no_delete before delete on staff_access_changes
            for each row
            begin select raise(abort, 'staff_access_changes: an access change cannot be deleted'); end
            SQL);
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::unprepared('drop trigger if exists staff_access_changes_final on staff_access_changes; drop function if exists staff_access_change_final();');
        }
        Schema::dropIfExists('staff_access_changes');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('deactivated_at');
        });
    }
};
