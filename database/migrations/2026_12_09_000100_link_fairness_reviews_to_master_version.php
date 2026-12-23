<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ties each fairness decision to the master it was taken on in staging:
     * master_version, content revision (items.version) and content hash.
     * A decision covers the item only while all three are still the item's.
     * When the master changes, the old decision stays as history and the item
     * needs a new fairness decision; other items are not affected.
     *
     * english_version keeps the packet's own label (v2, v3.1, ...), which is
     * the author's text version and not staging's master_version.
     *
     * Rounds on texts that never reached staging (earlier rounds of a re-review)
     * get no master link: they never cover the item.
     */
    public function up(): void
    {
        Schema::table('fairness_reviews', function (Blueprint $table) {
            $table->unsignedInteger('master_version')->nullable()->after('item_id');
            $table->unsignedInteger('item_version')->nullable()->after('master_version');
            $table->char('content_hash', 64)->nullable()->after('item_version');
        });

        // Decisions recorded before this change: the last round of each item was
        // checked against the English text in staging when it was recorded, so it
        // is linked to the item's current master.
        $last = DB::table('fairness_reviews')->select('item_id', DB::raw('max(round) as round'))->groupBy('item_id')->get();
        foreach ($last as $row) {
            $item = DB::table('items')->where('id', $row->item_id)->first(['master_version', 'version', 'content_hash']);
            DB::table('fairness_reviews')->where('item_id', $row->item_id)->where('round', $row->round)->update([
                'master_version' => $item->master_version,
                'item_version' => $item->version,
                'content_hash' => $item->content_hash,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('fairness_reviews', function (Blueprint $table) {
            $table->dropColumn(['master_version', 'item_version', 'content_hash']);
        });
    }
};
