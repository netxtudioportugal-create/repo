<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Dated revisions of an item's source record (authority_source,
     * authority_version, source_checked_on). These fields are not part of the
     * text or of content_hash: a revision raises no master_version and no
     * content revision. Each row keeps the old and the new value, the approval
     * it was made under, and the master it was made on.
     */
    public function up(): void
    {
        Schema::create('item_source_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('item_id')->constrained()->cascadeOnDelete();
            $table->string('field', 40);
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
            $table->string('approved_in', 500);
            $table->string('approved_on', 100);     // as written in the approval, e.g. "2026-12-10; headings 2026-12-11"
            $table->unsignedInteger('master_version');
            $table->unsignedInteger('item_version');
            $table->char('content_hash', 64);
            $table->string('recorded_from', 500)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['item_id', 'field']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('item_source_revisions');
    }
};
