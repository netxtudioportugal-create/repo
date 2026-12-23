<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * IP clearance decisions, taken by an admin. Each one is tied to the master
     * it was taken on (master_version, content revision, content hash) and
     * covers the item only while that master stays the same. Rows are never
     * changed or deleted: a new decision is a new row.
     *
     * items.ip_clearance keeps showing the latest decision on the current
     * master (pending when there is none).
     */
    public function up(): void
    {
        Schema::create('ip_clearances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('item_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('master_version');
            $table->unsignedInteger('item_version');
            $table->char('content_hash', 64);
            $table->string('decision', 20);              // cleared | not_cleared
            $table->string('reference');                 // document or record the decision rests on
            $table->text('note')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('decided_by_name');           // kept if the account is removed later
            $table->timestamp('created_at')->useCurrent();
            $table->index(['item_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ip_clearances');
    }
};
