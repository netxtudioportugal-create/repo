<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * BCBA content approvals as records of their own, from the signed lock or
     * approve-and-lock form: the English text approved (text_sha256), the form
     * and its date, who decided (as on the form) and who recorded it (the staff
     * account that entered it, by name). The approval covers the text, so a
     * change of source fields alone (same text_sha256) does not end it.
     *
     * Final in the database: no update, no delete; recorded_by may only become
     * NULL when the staff account is removed (the name stays).
     */
    public function up(): void
    {
        Schema::create('bcba_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('item_id')->constrained()->restrictOnDelete();
            $table->string('english_version', 20);          // as on the form, e.g. v1.0.1
            $table->char('text_sha256', 64);
            $table->string('full_record_v1', 64)->nullable(); // the fingerprint on the form, where it prints one
            $table->unsignedInteger('master_version');      // staging master when recorded
            $table->string('reference', 500);               // the signed form, by file name
            $table->date('signed_on');
            $table->string('decided_by');                   // who signed, as on the form
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('recorded_by_name');
            $table->string('recorded_from', 500)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['item_id', 'text_sha256']);
        });

        match (DB::connection()->getDriverName()) {
            'pgsql' => DB::unprepared(<<<'SQL'
                create or replace function bcba_approval_final() returns trigger language plpgsql as $$
                begin
                    if tg_op = 'DELETE' then
                        raise exception 'bcba_approvals %: an approval record cannot be deleted', old.id
                            using errcode = 'check_violation';
                    end if;
                    if new.item_id is distinct from old.item_id
                        or new.english_version is distinct from old.english_version
                        or new.text_sha256 is distinct from old.text_sha256
                        or new.full_record_v1 is distinct from old.full_record_v1
                        or new.master_version is distinct from old.master_version
                        or new.reference is distinct from old.reference
                        or new.signed_on is distinct from old.signed_on
                        or new.decided_by is distinct from old.decided_by
                        or new.recorded_by_name is distinct from old.recorded_by_name
                        or new.recorded_from is distinct from old.recorded_from
                        or new.created_at is distinct from old.created_at
                        or (new.recorded_by is distinct from old.recorded_by and new.recorded_by is not null) then
                        raise exception 'bcba_approvals %: an approval record cannot be changed', old.id
                            using errcode = 'check_violation';
                    end if;
                    return new;
                end $$;
                create trigger bcba_approvals_final before update or delete on bcba_approvals
                    for each row execute function bcba_approval_final();
                SQL),
            'sqlite' => $this->upSqlite(),
            default => null,
        };
    }

    private function upSqlite(): void
    {
        DB::unprepared(<<<'SQL'
            create trigger bcba_approvals_no_change before update on bcba_approvals
            for each row when new.item_id is not old.item_id or new.english_version is not old.english_version
                or new.text_sha256 is not old.text_sha256 or new.full_record_v1 is not old.full_record_v1
                or new.master_version is not old.master_version or new.reference is not old.reference
                or new.signed_on is not old.signed_on or new.decided_by is not old.decided_by
                or new.recorded_by_name is not old.recorded_by_name or new.recorded_from is not old.recorded_from
                or new.created_at is not old.created_at
                or (new.recorded_by is not old.recorded_by and new.recorded_by is not null)
            begin select raise(abort, 'bcba_approvals: an approval record cannot be changed'); end
            SQL);
        DB::unprepared(<<<'SQL'
            create trigger bcba_approvals_no_delete before delete on bcba_approvals
            for each row
            begin select raise(abort, 'bcba_approvals: an approval record cannot be deleted'); end
            SQL);
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::unprepared('drop trigger if exists bcba_approvals_final on bcba_approvals; drop function if exists bcba_approval_final();');
        }
        Schema::dropIfExists('bcba_approvals');
    }
};
