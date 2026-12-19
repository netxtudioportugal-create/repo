<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Each carry-over names the signed form it rests on (reference) and who
     * recorded it: the admin account that ran the import, with the person's
     * name as it was then (recorded_by_name), never a generic "Admin".
     * Rows written before this stay as they are (null in these columns).
     */
    public function up(): void
    {
        Schema::table('decision_carry_overs', function (Blueprint $table) {
            $table->string('reference', 500)->nullable()->after('basis');
            $table->foreignId('recorded_by')->nullable()->after('decided_on')->constrained('users')->nullOnDelete();
            $table->string('recorded_by_name')->nullable()->after('recorded_by');
        });
    }

    public function down(): void
    {
        Schema::table('decision_carry_overs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('recorded_by');
            $table->dropColumn(['reference', 'recorded_by_name']);
        });
    }
};
