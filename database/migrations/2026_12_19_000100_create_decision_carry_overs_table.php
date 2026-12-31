<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A decision kept for a new master whose candidate text is unchanged
     * (same text_sha256), on an explicit BCBA decision. It is not a new
     * decision and not a silent reuse: each row names the decision it keeps
     * (a fairness review or a language record), the master it was taken on,
     * the master it now covers, the text hash, and who decided and when.
     */
    public function up(): void
    {
        Schema::create('decision_carry_overs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('item_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);                      // fairness | translation
            $table->unsignedBigInteger('source_id');         // fairness_reviews.id or item_translations.id
            $table->unsignedInteger('from_master_version');
            $table->unsignedInteger('from_item_version');
            $table->char('from_content_hash', 64);
            $table->unsignedInteger('to_master_version');
            $table->unsignedInteger('to_item_version');
            $table->char('to_content_hash', 64);
            $table->char('text_sha256', 64);
            $table->string('basis', 500);                    // e.g. kept with unchanged text, BCBA decision of 2026-12-17
            $table->string('decided_by');                    // the BCBA who decided
            $table->date('decided_on');
            $table->string('recorded_from', 500)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['item_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('decision_carry_overs');
    }
};
