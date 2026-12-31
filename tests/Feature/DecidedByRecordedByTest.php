<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\DecisionCarryOver;
use App\Models\FairnessReview;
use App\Models\Item;
use App\Models\User;
use App\Services\MasterSourceCorrections;
use Tests\TestCase;

/**
 * A fictitious item (D-05-901, made only in the test database) goes through the
 * source_standard format correction: the carry-overs keep who decided
 * (Americo Silva, MS, BCBA, IBA) apart from who recorded them (Rômulo Oliveira).
 */
class DecidedByRecordedByTest extends TestCase
{
    private const CODE = 'D-05-901';

    private const DECIDED_BY = 'Americo Silva, MS, BCBA, IBA';

    private function fictitiousItem(): Item
    {
        $this->seedTaxonomy();

        $masters = $this->pilotStep(2, 'domain-d');
        $master = collect($masters['masters'])->firstWhere('item_code', 'D-05-001');
        $master['item_code'] = self::CODE;
        $master['stem'] = 'FICTITIOUS TEST ITEM. '.$master['stem'];
        $master['source_standard'] = 'RBT Ethics Code (2.0) 2.05';
        $master['language_notes'] = 'Fictitious test item, not a real record';
        unset($master['full_record']);
        $this->importFile(['masters' => [$master], 'languages' => []] + $masters);

        $languages = $this->pilotStep(3, 'domain-d');
        $rows = collect($languages['languages'])->where('item_code', 'D-05-001')
            ->map(fn ($row) => ['item_code' => self::CODE] + $row)->values()->all();
        $this->importFile(['masters' => [], 'languages' => $rows] + $languages);

        $item = Item::where('code', self::CODE)->sole();
        FairnessReview::create([
            'item_id' => $item->id, 'master_version' => $item->master_version, 'item_version' => $item->version,
            'content_hash' => $item->content_hash, 'round' => 1, 'english_version' => '1.2', 'decision' => 'approve',
            'reviewer' => 'Yamile Diaz Yut', 'reviewed_on' => '2026-12-11', 'packet' => 'Fictitious packet (test only)',
        ]);

        return $item->fresh(['translations']);
    }

    private function correction(Item $item): array
    {
        return ['corrections' => [[
            'item_code' => self::CODE,
            'from_master_version' => 1,
            'to_master_version' => 2,
            'text_sha256' => $item->textSha256(),
            'fields' => [
                'source_standard' => '2.05',
                'authority_source' => $item->authority_source,
                'authority_version' => $item->authority_version,
                'source_checked_on' => $item->source_checked_on?->format('Y-m-d'),
            ],
            'lock_note' => 'Fictitious test item, not a real record',
            'approval' => 'source_standard written as the bare standard number (fictitious test)',
            'approved_by' => self::DECIDED_BY,
            'approved_on' => '2026-12-22',
            'carry_over' => [
                'fairness' => true,
                'translations' => true,
                'basis' => 'Kept with unchanged text (fictitious test)',
                'reference' => 'Fictitious signed form (test only)',
            ],
        ]]];
    }

    public function test_a_fictitious_item_keeps_who_decided_apart_from_who_recorded(): void
    {
        $item = $this->fictitiousItem();
        $romulo = User::factory()->role(StaffRole::Admin)->create(['name' => 'Rômulo Oliveira', 'email' => 'romulo@example.com']);
        $file = $this->correction($item);

        // Dry run: shows who decided and who records, writes nothing.
        $dry = app(MasterSourceCorrections::class)->apply($file, dryRun: true, recorder: $romulo);
        $this->assertSame(0, DecisionCarryOver::count());
        $this->assertSame(1, Item::where('code', self::CODE)->value('master_version'));

        app(MasterSourceCorrections::class)->apply($file, source: 'fictitious test', recorder: $romulo);

        $carries = DecisionCarryOver::where('item_id', $item->id)->orderBy('id')->get();
        $this->assertSame(['fairness', 'translation', 'translation', 'translation', 'translation'], $carries->pluck('kind')->all());
        foreach ($carries as $c) {
            $this->assertSame(self::DECIDED_BY, $c->decided_by);
            $this->assertSame('Rômulo Oliveira', $c->recorded_by_name);
            $this->assertSame($romulo->id, $c->recorded_by);
            $this->assertNotSame($c->decided_by, $c->recorded_by_name);
        }

        // Evidence for the record, printed to the test log.
        $out = "\n=== Fictitious item ".self::CODE." (test database only) ===\n"
            .'dry run line: '.($dry['items'][0]['fairness'] ?? '(none)')."\n"
            ."id | kind        | master | decided_by                   | decided_on | recorded_by (user id) | recorded_by_name | reference\n";
        foreach ($carries as $c) {
            $out .= sprintf("%d | %-11s | %d → %d  | %s | %s | %d (%s) | %s | %s\n", $c->id, $c->kind, $c->from_master_version, $c->to_master_version,
                $c->decided_by, $c->decided_on instanceof \DateTimeInterface ? $c->decided_on->format('Y-m-d') : $c->decided_on,
                $c->recorded_by, User::find($c->recorded_by)->email, $c->recorded_by_name, $c->reference);
        }
        $fresh = Item::where('code', self::CODE)->with('translations')->sole();
        $out .= "item now: source_standard {$fresh->source_ref}, master_version {$fresh->master_version}, text_sha256 "
            .($fresh->textSha256() === $file['corrections'][0]['text_sha256'] ? 'unchanged' : 'CHANGED')."\n";
        fwrite(STDERR, $out);

        // Records are never changed afterwards.
        $this->expectException(\Throwable::class);
        $carries->first()->update(['decided_by' => 'Someone Else']);
    }
}
