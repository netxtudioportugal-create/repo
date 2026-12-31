<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Adds the task labels of database/data/taxonomy.json that a task does not
     * have yet in a locale (A to E in pt-BR, es-419, uk-UA, ru-UA). A label
     * already stored is never replaced. Internal labels for staff screens;
     * official task wording is never stored.
     */
    public function up(): void
    {
        $tasks = json_decode(file_get_contents(database_path('data/taxonomy.json')), true, flags: JSON_THROW_ON_ERROR)['tasks'];

        foreach (DB::table('tasks')->get(['id', 'code', 'labels']) as $task) {
            if (! isset($tasks[$task->code])) {
                continue;
            }
            $stored = json_decode($task->labels, true) ?: [];
            $labels = $stored + $tasks[$task->code]['labels'];
            if ($labels != $stored) {
                DB::table('tasks')->where('id', $task->id)->update(['labels' => json_encode($labels, JSON_UNESCAPED_UNICODE)]);
            }
        }
    }

    public function down(): void
    {
        // Labels added here are not removed.
    }
};
