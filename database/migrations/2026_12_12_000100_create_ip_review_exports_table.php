<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Who exported unreleased item text for IP review, when, which domains,
     * how many items and the sha256 of the file they received.
     */
    public function up(): void
    {
        Schema::create('ip_review_exports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('exported_by');          // name, or "console"
            $table->string('channel', 10);          // web | console
            $table->string('domains', 40);
            $table->unsignedInteger('item_count');
            $table->char('file_sha256', 64);
            $table->boolean('hashes_match');
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ip_review_exports');
    }
};
