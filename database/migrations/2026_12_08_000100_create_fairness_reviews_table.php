<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Fairness decisions transcribed from signed review packets: one row per
     * item and round. A recorded decision is never changed; a new round is a
     * new row. Recording a decision does not change the item's status.
     */
    public function up(): void
    {
        Schema::create('fairness_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('item_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('round');
            $table->string('english_version', 20);        // e.g. 1.3, as named in the packet
            $table->string('fingerprint', 64)->nullable(); // as printed in the packet, when it prints one
            $table->json('checks');                       // the six checks: ok | issue
            $table->string('decision', 10);               // approve | revise | reject
            $table->text('note')->nullable();
            $table->string('reviewer');
            $table->date('reviewed_on');
            $table->boolean('independence_confirmed');
            $table->string('packet');                     // signed packet the decision comes from
            $table->string('recorded_from')->nullable();  // import batch and step
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['item_id', 'round']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fairness_reviews');
    }
};
