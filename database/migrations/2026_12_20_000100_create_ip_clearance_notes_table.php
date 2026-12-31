<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A correction note on an IP clearance entry: it explains an entry (for
     * example who asked for a void and where) without changing it. The entry
     * keeps its decision, its "By" name and its void reason exactly as they
     * were recorded; the note is added next to it, with who wrote it and when.
     *
     * Notes are final, like the entries: the database refuses to change or
     * delete one, whoever runs the statement. written_by may only become NULL,
     * which is what the database does when the staff account is removed; the
     * name stays. An entry that has a note cannot be deleted.
     */
    public function up(): void
    {
        Schema::create('ip_clearance_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ip_clearance_id')->constrained()->restrictOnDelete();
            $table->text('note');
            $table->foreignId('written_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('written_by_name');              // kept if the account is removed later
            $table->timestamp('created_at')->useCurrent();
            $table->index('ip_clearance_id');
        });

        match (DB::connection()->getDriverName()) {
            'pgsql' => DB::unprepared(<<<'SQL'
                create or replace function ip_clearance_note_final() returns trigger language plpgsql as $$
                begin
                    if tg_op = 'DELETE' then
                        raise exception 'ip_clearance_notes %: a correction note cannot be deleted', old.id
                            using errcode = 'check_violation';
                    end if;
                    if new.ip_clearance_id is distinct from old.ip_clearance_id
                        or new.note is distinct from old.note
                        or new.written_by_name is distinct from old.written_by_name
                        or new.created_at is distinct from old.created_at
                        or (new.written_by is distinct from old.written_by and new.written_by is not null) then
                        raise exception 'ip_clearance_notes %: a correction note cannot be changed', old.id
                            using errcode = 'check_violation';
                    end if;
                    return new;
                end $$;
                create trigger ip_clearance_notes_final before update or delete on ip_clearance_notes
                    for each row execute function ip_clearance_note_final();
                SQL),
            'sqlite' => $this->upSqlite(),
            default => null,
        };
    }

    private function upSqlite(): void
    {
        DB::unprepared(<<<'SQL'
            create trigger ip_clearance_notes_no_change before update on ip_clearance_notes
            for each row when new.ip_clearance_id is not old.ip_clearance_id
                or new.note is not old.note
                or new.written_by_name is not old.written_by_name
                or new.created_at is not old.created_at
                or (new.written_by is not old.written_by and new.written_by is not null)
            begin select raise(abort, 'ip_clearance_notes: a correction note cannot be changed'); end
            SQL);
        DB::unprepared(<<<'SQL'
            create trigger ip_clearance_notes_no_delete before delete on ip_clearance_notes
            for each row
            begin select raise(abort, 'ip_clearance_notes: a correction note cannot be deleted'); end
            SQL);
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::unprepared('drop trigger if exists ip_clearance_notes_final on ip_clearance_notes; drop function if exists ip_clearance_note_final();');
        }
        Schema::dropIfExists('ip_clearance_notes');
    }
};
