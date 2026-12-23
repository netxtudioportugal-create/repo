<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Deletes the IP clearance test entry on C-01-001 (reference "test. is ok",
     * recorded 2026-12-09 to try the buttons, voided 2026-12-10), as decided
     * by Rômulo Oliveira on 2026-12-18. Only void entries with exactly that
     * reference on C-01-001 are deleted; a valid decision is never deleted.
     * The item's IP state is then set from its remaining valid decisions.
     */
    public function up(): void
    {
        $item = DB::table('items')->where('code', 'C-01-001')->first();
        if (! $item) {
            return;
        }

        $ids = DB::table('ip_clearances')
            ->where('item_id', $item->id)
            ->whereNotNull('voided_at')
            ->get()
            ->filter(fn ($c) => mb_strtolower(trim($c->reference)) === 'test. is ok')
            ->pluck('id');

        DB::table('ip_clearances')->whereIn('id', $ids)->delete();

        $valid = DB::table('ip_clearances')
            ->where('item_id', $item->id)->whereNull('voided_at')
            ->where('master_version', $item->master_version)->where('item_version', $item->version)->where('content_hash', $item->content_hash)
            ->orderByDesc('id')->value('decision');
        DB::table('items')->where('id', $item->id)->update(['ip_clearance' => $valid ?? 'pending']);
    }

    public function down(): void
    {
        // A deleted test entry is not restored.
    }
};
