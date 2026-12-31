<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * recorded_from grows when a signed packet completes a decision-only entry
     * (the original import, then where the checks were transcribed from), and
     * a packet name with its source note can pass 255 characters. Both become
     * text; no value changes.
     */
    public function up(): void
    {
        Schema::table('fairness_reviews', function (Blueprint $table) {
            $table->text('packet')->change();
            $table->text('recorded_from')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('fairness_reviews', function (Blueprint $table) {
            $table->string('packet')->change();
            $table->string('recorded_from')->nullable()->change();
        });
    }
};
