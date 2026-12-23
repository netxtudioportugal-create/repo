<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Carry-overs written before decision_carry_overs.reference existed (for
     * example B-02-002 and B-03-003 on staging) have no signed form on the
     * row. The row is never changed; the signed form is cited here instead,
     * once per carry-over, with who cited it and when. Final in the database:
     * no update, no delete; written_by may only become NULL when the staff
     * account is removed. A carry-over that has a citation cannot be deleted.
     */
    public function up(): void
    {
        Schema::create('carry_over_references', function (Blueprint $table) {
            $table->id();
            $table->foreignId('decision_carry_over_id')->unique()->constrained()->restrictOnDelete();
            $table->string('reference', 500);               // the signed form: file name, where it is kept, date
            $table->foreignId('written_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('written_by_name');
            $table->timestamp('created_at')->useCurrent();
        });

        match (DB::connection()->getDriverName()) {
            'pgsql' => DB::unprepared(<<<'SQL'
                create or replace function carry_over_reference_final() returns trigger language plpgsql as $$
                begin
                    if tg_op = 'DELETE' then
                        raise exception 'carry_over_references %: a citation cannot be deleted', old.id
                            using errcode = 'check_violation';
                    end if;
                    if new.decision_carry_over_id is distinct from old.decision_carry_over_id
                        or new.reference is distinct from old.reference
                        or new.written_by_name is distinct from old.written_by_name
                        or new.created_at is distinct from old.created_at
                        or (new.written_by is distinct from old.written_by and new.written_by is not null) then
                        raise exception 'carry_over_references %: a citation cannot be changed', old.id
                            using errcode = 'check_violation';
                    end if;
                    return new;
                end $$;
                create trigger carry_over_references_final before update or delete on carry_over_references
                    for each row execute function carry_over_reference_final();
                SQL),
            'sqlite' => $this->upSqlite(),
            default => null,
        };
    }

    private function upSqlite(): void
    {
        DB::unprepared(<<<'SQL'
            create trigger carry_over_references_no_change before update on carry_over_references
            for each row when new.decision_carry_over_id is not old.decision_carry_over_id
                or new.reference is not old.reference
                or new.written_by_name is not old.written_by_name
                or new.created_at is not old.created_at
                or (new.written_by is not old.written_by and new.written_by is not null)
            begin select raise(abort, 'carry_over_references: a citation cannot be changed'); end
            SQL);
        DB::unprepared(<<<'SQL'
            create trigger carry_over_references_no_delete before delete on carry_over_references
            for each row
            begin select raise(abort, 'carry_over_references: a citation cannot be deleted'); end
            SQL);
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::unprepared('drop trigger if exists carry_over_references_final on carry_over_references; drop function if exists carry_over_reference_final();');
        }
        Schema::dropIfExists('carry_over_references');
    }
};
