<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\FairnessReview;
use App\Models\Item;
use App\Models\User;
use App\Services\ItemImporter;
use App\Services\ItemWorkflow;
use App\Support\LegacyContentHash;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * F-04-001 kept the hash the original importer wrote in October; its text is
 * unchanged. The repair moves it, and the decisions tied to it, to the
 * current formula, and touches nothing else.
 */
class LegacyContentHashTest extends TestCase
{
    /** Staging as it is: F-04-001 with the October hash, and decisions recorded on that hash. */
    private function stagingWithLegacyHash(): Item
    {
        $this->seedBank();
        Item::whereIn('code', ['A-01', 'A-02', 'B-01', 'B-02', 'C-01', 'C-02', 'D-01', 'D-02', 'E-01', 'E-02'])->update(['status' => 'retired']);
        $item = Item::where('code', 'F-04-001')->with('domain', 'task', 'translations')->first();
        $old = LegacyContentHash::originalFormula($item);
        DB::table('items')->where('id', $item->id)->update(['content_hash' => $old]);
        DB::table('fairness_reviews')->where('item_id', $item->id)->update(['content_hash' => $old]);
        app(ItemWorkflow::class)->recordIpClearance($item->fresh(), User::factory()->role(StaffRole::Admin)->create(), 'cleared', 'Memo');

        return $item->fresh();
    }

    public function test_the_october_hash_is_the_original_formula_on_todays_text(): void
    {
        $item = $this->stagingWithLegacyHash();

        // The value seen on staging, computed by the original importer from the October bank.
        $this->assertSame('0800d9423165a15e0f2d143727a1e28524e3f214e8e017475e1136b45168c1c7', $item->content_hash);
        $this->assertNotSame($item->content_hash, app(ItemImporter::class)->recomputedHash($item));
    }

    public function test_repair_moves_the_item_and_its_decisions_to_the_current_hash(): void
    {
        $item = $this->stagingWithLegacyHash();
        $others = DB::table('items')->where('id', '!=', $item->id)->orderBy('id')->get()->toJson();
        $text = DB::table('item_translations')->orderBy('id')->get()->toJson();

        $report = LegacyContentHash::repair();

        $this->assertSame(['repaired' => ['F-04-001'], 'left' => []], $report);
        $item = Item::where('code', 'F-04-001')->with('fairnessReviews', 'ipClearances')->first();
        $this->assertSame(app(ItemImporter::class)->recomputedHash($item), $item->content_hash);
        $this->assertSame('adb0a7ffb66ecb6050e0baf6ad0e9406d8afec5e02456f0d26f7ab9c2400a104', $item->content_hash);
        $this->assertSame('approve', $item->currentFairnessReview()->decision, 'the fairness decision still covers the same text');
        $this->assertSame('cleared', $item->currentIpClearance()->decision);
        $this->assertSame([1, 1], [$item->master_version, $item->version], 'no new version: the text did not change');

        $this->assertSame($others, DB::table('items')->where('id', '!=', $item->id)->orderBy('id')->get()->toJson());
        $this->assertSame($text, DB::table('item_translations')->orderBy('id')->get()->toJson());
        $this->assertSame(['repaired' => [], 'left' => []], LegacyContentHash::repair(), 'safe to run again');
    }

    public function test_a_mismatch_that_is_not_the_old_formula_is_left_alone(): void
    {
        $this->seedBank();
        $item = Item::where('code', 'B-01-001')->first();
        DB::table('item_translations')->where('item_id', $item->id)->where('locale', 'en-US')->update(['stem' => 'Edited outside the importer.']);
        $before = $item->content_hash;

        $report = LegacyContentHash::repair();

        $this->assertContains('B-01-001', $report['left']);
        $this->assertSame($before, $item->fresh()->content_hash);
        $this->assertSame(0, FairnessReview::where('content_hash', '!=', DB::raw('content_hash'))->count());
    }

    public function test_the_export_then_shows_yes_for_all_43(): void
    {
        $this->stagingWithLegacyHash();
        LegacyContentHash::repair();
        User::factory()->role(StaffRole::Admin)->create(['name' => 'Rômulo Oliveira', 'email' => 'exporter@example.com']);
        $path = storage_path('framework/testing/ip-export.csv');

        $this->artisan('items:export-ip', ['--path' => $path, '--by' => 'exporter@example.com'])->expectsOutputToContain('content_hash matches the stored text for every item.')->assertSuccessful();
    }
}
