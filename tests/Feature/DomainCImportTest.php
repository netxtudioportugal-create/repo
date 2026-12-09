<?php

namespace Tests\Feature;

use App\Enums\ItemStatus;
use App\Models\FairnessReview;
use App\Models\IpClearance;
use App\Models\Item;
use App\Models\ItemTranslation;
use App\Services\FairnessDecisions;
use App\Services\LanguageCorrections;
use App\Services\TerminologyImporter;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Domain C, batch 1, single import file v1: step 2 (11 English masters), then
 * step 4 (retire C-01 and C-02) and step 5 (Yamile's fairness decisions).
 * Step 3 waits: its language rows carry rationales only.
 */
class DomainCImportTest extends TestCase
{
    private const CODES = ['C-01-001', 'C-02-001', 'C-03-001', 'C-04-001', 'C-05-001', 'C-06-001', 'C-07-001', 'C-08-001', 'C-09-001', 'C-10-001', 'C-11-001'];

    /** Staging before Domain C: 42 items, 243 language records. */
    private function seedStaging(): void
    {
        $this->seedTaxonomy();
        app(TerminologyImporter::class)->import(array_map(fn ($f) => $this->readJson($f), glob(config('examprep.terminology.path').'/*.json')));
        $this->importFile($this->readJson(config('examprep.items_file')));
        foreach ([3, 4, 5, 6] as $step) {
            $this->importFile($this->pilotStep($step));
        }
        foreach ([2, 3] as $step) {
            $this->importFile($this->pilotStep($step, 'domain-b'));
        }
        app(LanguageCorrections::class)->apply($this->pilotStep(1, 'ptbr-corrections-v1')['corrections']);
        foreach ([2, 3] as $step) {
            $this->importFile($this->pilotStep($step, 'domain-a'));
        }
        app(LanguageCorrections::class)->apply($this->pilotStep(1, 'domain-a-a05-correction-v1')['corrections']);
    }

    public function test_step_2_eleven_english_masters(): void
    {
        $this->seedStaging();
        $this->assertSame([42, 243], [Item::count(), ItemTranslation::count()]);
        $before = DB::table('item_translations')->orderBy('id')->get()->toJson();

        $this->artisan('pilot:import', ['--batch' => 'domain-c', '--step' => 2])->expectsOutputToContain('Keys: A2 B3 C3 D3')->assertSuccessful();

        $this->assertSame([53, 254], [Item::count(), ItemTranslation::count()]);
        $this->assertSame($before, DB::table('item_translations')->where('id', '<=', json_decode($before, true)[242]['id'])->orderBy('id')->get()->toJson());
        $items = Item::whereIn('code', self::CODES)->with('task', 'translations')->get()->keyBy('code');
        foreach ($items as $code => $item) {
            $this->assertSame([1, ItemStatus::Draft, 'pending', false], [$item->master_version, $item->status, $item->ip_clearance, $item->source_review_hold], $code);
            $this->assertSame(['en-US'], $item->translations->pluck('locale')->all());
            $this->assertNull($item->target_misconception, 'is_target_misconception is False on every option');

            // The content hash in the notes is sha256 of stem, options A to D and rationales A to D, one per line.
            $t = $item->translations->first();
            preg_match('/sha256 (\w+)/', $t->language_notes, $m);
            $rationales = array_map(fn ($l) => $l === $item->getAttribute('key') ? $t->rationale : $t->option_rationales[$l], ['A', 'B', 'C', 'D']);
            $this->assertStringStartsWith($m[1], hash('sha256', implode("\n", [$t->stem, ...array_values($t->options), ...$rationales])), $code);
        }
        $this->assertSame(['A' => 2, 'B' => 3, 'C' => 3, 'D' => 3], $items->countBy(fn ($i) => $i->getAttribute('key'))->sortKeys()->all());
        $this->assertSame(0, IpClearance::count(), 'no IP decision for these items');
        $this->assertSame(0, DB::table('item_translations')->select('item_id', 'locale', 'version')->groupBy('item_id', 'locale', 'version')->havingRaw('count(*) > 1')->count());
    }

    public function test_step_4_retires_the_two_prototypes_only(): void
    {
        $this->seedStaging();
        $this->importFile($this->pilotStep(2, 'domain-c'));
        \App\Models\User::factory()->role(\App\Enums\StaffRole::Admin)->create(['email' => 'admin@example.com']);

        $this->artisan('items:retire', ['codes' => ['C-01', 'C-02'], '--by' => 'admin@example.com', '--note' => 'Prototype replaced by Domain C batch 1.'])->assertSuccessful();

        $this->assertSame(2, Item::whereIn('code', ['C-01', 'C-02'])->where('status', 'retired')->count());
        $this->assertEqualsCanonicalizing(self::CODES, Item::availableTo(true)->whereHas('domain', fn ($q) => $q->where('code', 'C'))->pluck('code')->all());
    }

    public function test_step_5_fairness_decisions_tie_to_the_real_masters(): void
    {
        $this->seedStaging();
        $this->importFile($this->pilotStep(2, 'domain-c'));
        $before = [DB::table('items')->orderBy('id')->get()->toJson(), DB::table('item_translations')->orderBy('id')->get()->toJson()];

        $report = app(FairnessDecisions::class)->record($this->pilotStep(1, 'domain-c-fairness-v1')['fairness']);

        $this->assertCount(18, $report['recorded']);
        $current = Item::whereIn('code', self::CODES)->with('fairnessReviews')->get()->map->currentFairnessReview();
        $this->assertCount(11, $current->filter());
        $this->assertSame(['approve'], $current->pluck('decision')->unique()->values()->all());
        $this->assertSame(7, FairnessReview::whereNull('master_version')->count(), 'earlier rounds on texts that never reached staging');
        $this->assertSame($before, [DB::table('items')->orderBy('id')->get()->toJson(), DB::table('item_translations')->orderBy('id')->get()->toJson()]);
    }
}
