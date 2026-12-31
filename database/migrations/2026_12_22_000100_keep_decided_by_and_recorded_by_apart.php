<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Who decided and who entered it are kept apart (IP Clearance
     * Authorization v5).
     *
     * - ip_clearances gets recorded_by / recorded_by_name: the staff account
     *   that entered the decision and its name then. decided_by_name is the
     *   person who took the decision (for example Americo Silva, with the
     *   signed document); decided_by is that person's account when there is
     *   one. Rows written before this keep NULL in the new columns.
     *
     * - recorder_notes: for records entered before the two were kept apart
     *   (IP entries, IP correction notes, decision carry-overs), a note that
     *   says who actually entered the record and who authorized it. The record
     *   itself is never changed. Final like the records: no update, no delete;
     *   written_by may only become NULL when the staff account is removed.
     */
    public function up(): void
    {
        Schema::table('ip_clearances', function (Blueprint $table) {
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('recorded_by_name')->nullable();
        });

        Schema::create('recorder_notes', function (Blueprint $table) {
            $table->id();
            $table->string('subject_table', 40);            // ip_clearances | ip_clearance_notes | decision_carry_overs
            $table->unsignedBigInteger('subject_id');
            $table->string('recorded_by_name');             // who actually entered the record
            $table->string('authorized_by_name')->nullable(); // who authorized it, e.g. the person who decided
            $table->text('note')->nullable();
            $table->foreignId('written_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('written_by_name');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['subject_table', 'subject_id']);
        });

        match (DB::connection()->getDriverName()) {
            'pgsql' => $this->upPostgres(),
            'sqlite' => $this->upSqlite(),
            default => null,
        };
    }

    private function upPostgres(): void
    {
        DB::unprepared(<<<'SQL'
            create or replace function recorder_note_final() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' then
                    raise exception 'recorder_notes %: a recorder note cannot be deleted', old.id
                        using errcode = 'check_violation';
                end if;
                if new.subject_table is distinct from old.subject_table
                    or new.subject_id is distinct from old.subject_id
                    or new.recorded_by_name is distinct from old.recorded_by_name
                    or new.authorized_by_name is distinct from old.authorized_by_name
                    or new.note is distinct from old.note
                    or new.written_by_name is distinct from old.written_by_name
                    or new.created_at is distinct from old.created_at
                    or (new.written_by is distinct from old.written_by and new.written_by is not null) then
                    raise exception 'recorder_notes %: a recorder note cannot be changed', old.id
                        using errcode = 'check_violation';
                end if;
                return new;
            end $$;
            create trigger recorder_notes_final before update or delete on recorder_notes
                for each row execute function recorder_note_final();
            SQL);
    }

    private function upSqlite(): void
    {
        DB::unprepared(<<<'SQL'
            create trigger recorder_notes_no_change before update on recorder_notes
            for each row when new.subject_table is not old.subject_table
                or new.subject_id is not old.subject_id
                or new.recorded_by_name is not old.recorded_by_name
                or new.authorized_by_name is not old.authorized_by_name
                or new.note is not old.note
                or new.written_by_name is not old.written_by_name
                or new.created_at is not old.created_at
                or (new.written_by is not old.written_by and new.written_by is not null)
            begin select raise(abort, 'recorder_notes: a recorder note cannot be changed'); end
            SQL);
        DB::unprepared(<<<'SQL'
            create trigger recorder_notes_no_delete before delete on recorder_notes
            for each row
            begin select raise(abort, 'recorder_notes: a recorder note cannot be deleted'); end
            SQL);

        // Adding a constrained column can make SQLite rebuild ip_clearances, which
        // drops its triggers (see make_record_times_final_in_database): put them back.
        DB::unprepared('drop trigger if exists ip_clearances_created_at_final');
        DB::unprepared(<<<'SQL'
            create trigger ip_clearances_created_at_final before update of created_at on ip_clearances
            for each row when new.created_at is not old.created_at
            begin select raise(abort, 'ip_clearances: the record time cannot be changed'); end
            SQL);
        DB::unprepared('drop trigger if exists ip_clearances_void_final');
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

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::unprepared('drop trigger if exists recorder_notes_final on recorder_notes; drop function if exists recorder_note_final();');
        }
        Schema::dropIfExists('recorder_notes');
        Schema::table('ip_clearances', function (Blueprint $table) {
            $table->dropConstrainedForeignId('recorded_by');
            $table->dropColumn('recorded_by_name');
        });
    }
};
