<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\Item;
use App\Models\User;
use App\Services\ItemWorkflow;
use Tests\TestCase;

/** Export of the 43 items in use (F, A, B, C) for IP review, after the test entry on C-01-001 is voided. */
class ExportForIpReviewTest extends TestCase
{
    private function rows(string $path): array
    {
        $lines = array_map('str_getcsv', file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
        $header = array_map(fn ($h) => ltrim($h, "\u{FEFF}"), array_shift($lines));

        return array_map(fn ($l) => array_combine($header, $l), $lines);
    }

    private function export(): array
    {
        User::firstOrCreate(['email' => 'exporter@example.com'], ['name' => 'Rômulo Oliveira', 'role' => StaffRole::Admin, 'password' => 'not-used-in-tests']);
        $path = storage_path('framework/testing/ip-export.csv');
        $this->artisan('items:export-ip', ['--path' => $path, '--by' => 'exporter@example.com'])->expectsOutputToContain('43 item(s) exported')->assertSuccessful();

        return $this->rows($path);
    }

    public function test_43_items_in_use_with_both_hashes_and_ip_pending_after_the_void(): void
    {
        $this->seedBank();
        Item::whereIn('code', ['A-01', 'A-02', 'B-01', 'B-02', 'C-01', 'C-02', 'D-01', 'D-02', 'E-01', 'E-02'])->update(['status' => 'retired']);
        $admin = User::factory()->role(StaffRole::Admin)->create(['name' => 'Americo Silva']);
        $test = app(ItemWorkflow::class)->recordIpClearance(Item::where('code', 'C-01-001')->first(), $admin, 'cleared', 'test. is ok');
        app(ItemWorkflow::class)->voidIpClearance($test, $admin, 'Test on a real item.');

        $rows = $this->export();

        $this->assertCount(43, $rows);
        $this->assertEquals(['F' => 14, 'A' => 10, 'B' => 8, 'C' => 11], collect($rows)->countBy('domain')->all());
        $this->assertSame(['pending'], array_values(array_unique(array_column($rows, 'ip_clearance_current_master'))));
        $this->assertSame(['yes'], array_values(array_unique(array_column($rows, 'content_hash_matches_text'))));
        $this->assertSame([], array_intersect(array_column($rows, 'item_code'), ['A-01', 'B-01', 'C-01', 'C-02']), 'retired prototypes are left out');

        foreach ($rows as $r) {
            $item = Item::where('code', $r['item_code'])->first();
            $this->assertSame($item->content_hash, $r['content_hash']);
            $this->assertSame(64, strlen($r['text_sha256']));
            $text = implode("\n", [$r['stem'], $r['option_a'], $r['option_b'], $r['option_c'], $r['option_d'], $r['rationale_a'], $r['rationale_b'], $r['rationale_c'], $r['rationale_d']]);
            $this->assertSame(hash('sha256', $text), $r['text_sha256'], 'text_sha256 can be recomputed from the exported text');
            $this->assertNotSame('', $r['rationale_'.strtolower($r['key'])]);
        }

        // For Domain C the text hash is the "content hash" of the import file's English notes.
        foreach (collect($rows)->where('domain', 'C') as $r) {
            preg_match('/sha256 (\w+)/', $r['english_lock_note'], $m);
            $this->assertStringStartsWith($m[1], $r['text_sha256'], $r['item_code']);
        }

        $c01 = collect($rows)->firstWhere('item_code', 'C-01-001');
        $this->assertStringStartsWith('approve (round 1, Yamile Diaz Yut', $c01['fairness_current_master']);
    }

    public function test_stdout_and_read_only(): void
    {
        $this->seedBank();
        User::factory()->role(StaffRole::Admin)->create(['name' => 'Rômulo Oliveira', 'email' => 'exporter@example.com']);
        $before = \Illuminate\Support\Facades\DB::table('items')->orderBy('id')->get()->toJson();

        $this->artisan('items:export-ip', ['--stdout' => true, '--domains' => 'C', '--by' => 'exporter@example.com'])->expectsOutputToContain('item_code,domain')->assertSuccessful();

        $this->assertSame($before, \Illuminate\Support\Facades\DB::table('items')->orderBy('id')->get()->toJson());
    }
}
