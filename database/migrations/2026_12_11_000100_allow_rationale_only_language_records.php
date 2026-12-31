<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Mirror Mode (Domain C plan v1.2): a language record may translate the
     * rationales only. Its stem and options are left empty, and candidates see
     * the English question and options with the rationales in their language.
     * The en-US master text still always has a stem and options (the importer
     * requires them). No existing row changes.
     */
    public function up(): void
    {
        Schema::table('item_translations', function (Blueprint $table) {
            $table->text('stem')->nullable()->change();
            $table->json('options')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('item_translations')->whereNull('stem')->orWhereNull('options')->exists()) {
            throw new RuntimeException('Rationale-only (Mirror Mode) language records exist. Remove them before rolling back; this rollback does not delete or fill records.');
        }

        Schema::table('item_translations', function (Blueprint $table) {
            $table->text('stem')->nullable(false)->change();
            $table->json('options')->nullable(false)->change();
        });
    }
};
