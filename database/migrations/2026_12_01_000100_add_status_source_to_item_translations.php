<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Where the current language_status came from when it was not a step
     * import: the corrections file that recorded a documented review. Like a
     * decision taken by a language reviewer in staging (status_set_by), an
     * import of an earlier step never overwrites it.
     */
    public function up(): void
    {
        Schema::table('item_translations', function (Blueprint $table) {
            $table->string('status_source')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('item_translations', function (Blueprint $table) {
            $table->dropColumn('status_source');
        });
    }
};
