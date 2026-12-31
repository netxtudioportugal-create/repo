<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A decision can be recorded from a signed import file that states the
     * decision but not the six checks or the independence statement (the
     * packet itself was not attached). Those stay null, never filled in:
     * null means "not transcribed", not "ok".
     */
    public function up(): void
    {
        Schema::table('fairness_reviews', function (Blueprint $table) {
            $table->json('checks')->nullable()->change();
            $table->boolean('independence_confirmed')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('fairness_reviews', function (Blueprint $table) {
            $table->json('checks')->nullable(false)->change();
            $table->boolean('independence_confirmed')->nullable(false)->change();
        });
    }
};
