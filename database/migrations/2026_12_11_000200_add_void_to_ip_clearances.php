<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An IP clearance entry recorded in error (for example a test on a real
     * item) can be voided by an admin. The entry stays in the history with
     * who voided it, when and why, but it is no longer a decision: it never
     * counts as the item's IP clearance and never unlocks release. Voiding is
     * not a "not cleared" decision.
     */
    public function up(): void
    {
        Schema::table('ip_clearances', function (Blueprint $table) {
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('voided_by_name')->nullable();
            $table->text('void_reason')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ip_clearances', function (Blueprint $table) {
            $table->dropConstrainedForeignId('voided_by');
            $table->dropColumn(['voided_at', 'voided_by_name', 'void_reason']);
        });
    }
};
