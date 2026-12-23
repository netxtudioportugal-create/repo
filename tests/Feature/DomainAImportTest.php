<?php

namespace Tests\Feature;

use App\Enums\ItemStatus;
use App\Enums\LanguageStatus;
use App\Models\Item;
use App\Models\ItemTranslation;
use App\Models\TerminologyTerm;
use App\Services\LanguageCorrections;
use App\Services\PilotEvidence;
use App\Services\TerminologyImporter;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Domain A, batches 1 and 2, all locales, single import file v1: step 2 only
 * (10 English masters). Steps 1 and 3 wait for v2 of the file.
 */
class DomainAImportTest extends TestCase
{
    private const CODES = ['A-01-001', 'A-01-002', 'A-02-001', 'A-02-002', 'A-03-001', 'A-04-001', 'A-05-001', 'A-06-001', 'A-07-001', 'A-08-001'];

    /** Staging before Domain A: Ethics and Domain B imported, prototypes retired. */
    private function seedStaging(): void
    {
        $this->seedTaxonomy();
        app(TerminologyImporter::class)->import(array_map(fn ($f) => $this->readJson($f), glob(config('examprep.terminology.path').'/*.json')));
        $this->importFile($this->readJson(config('examprep.items_file')));
        foreach ([3, 4, 5, 6] as $step) {
            $this->importFile($this->pilotStep($step));
        }
        app(TerminologyImporter::class)->import($this->pilotStep(1, 'domain-b')['terminology']);
        foreach ([2, 3] as $step) {
            $this->importFile($this->pilotStep($step, 'domain-b'));
        }
        Item::whereIn('code', ['A-01', 'A-02', 'B-01', 'B-02', 'C-01', 'C-02', 'D-01', 'D-02', 'E-01', 'E-02'])->update(['status' => 'retired']);
    }

    public function test_step_2_ten_english_masters(): void
    {
        $this->seedStaging();
        $terms = TerminologyTerm::count();
        $others = [DB::table('item_translations')->orderBy('id')->get()->toJson(), Item::where('code', 'not like', 'A-0_-00_')->orderBy('id')->get()->toJson()];

        $this->artisan('pilot:import', ['--batch' => 'domain-a', '--step' => 2])
            ->expectsOutputToContain('Keys: A2 B3 C3 D2')->assertSuccessful();

        $items = Item::whereIn('code', self::CODES)->with('task', 'translations')->get()->keyBy('code');
        $this->assertCount(10, $items);
        foreach ($items as $code => $item) {
            $this->assertSame([1, ItemStatus::Draft, 'pending', false], [$item->master_version, $item->status, $item->ip_clearance, $item->source_review_hold], $code);
            $this->assertSame(['en-US'], $item->translations->pluck('locale')->all(), $code);
            $this->assertCount(4, $item->translations->first()->options);
            $this->assertStringContainsString('LOCKED 2026-10-', $item->translations->first()->language_notes);
        }
        $this->assertSame(['A' => 2, 'B' => 3, 'C' => 3, 'D' => 2], $items->countBy(fn ($i) => $i->getAttribute('key'))->sortKeys()->all());
        $this->assertSame(['A.1' => 2, 'A.2' => 2, 'A.3' => 1, 'A.4' => 1, 'A.5' => 1, 'A.6' => 1, 'A.7' => 1, 'A.8' => 1],
            $items->countBy(fn ($i) => $i->task->code)->sortKeys()->all());
        $this->assertStringContainsString('English master v2', $items['A-04-001']->translations->first()->language_notes);
        $this->assertSame('2.02', $items['A-08-001']->source_ref);
        $this->assertNull($items['A-01-001']->source_ref, 'the literal "None" in the sheet is stored as empty');

        // Nothing else changes: no terminology, no language records, no other item.
        $this->assertSame($terms, TerminologyTerm::count());
        $this->assertSame(0, ItemTranslation::whereIn('item_id', $items->pluck('id'))->where('locale', '!=', 'en-US')->count());
        $this->assertSame($others[1], Item::where('code', 'not like', 'A-0_-00_')->orderBy('id')->get()->toJson());
        $this->assertSame(0, Item::availableTo(false)->whereIn('code', self::CODES)->count());

        $evidence = app(PilotEvidence::class)->collect('A', PilotEvidence::batchCodes('domain-a'));
        $this->assertCount(10, $evidence['masters']);
        $this->assertSame(['A' => 2, 'B' => 3, 'C' => 3, 'D' => 2], $evidence['keys']);
    }

    public function test_rerunning_step_2_changes_nothing(): void
    {
        $this->seedStaging();
        $this->artisan('pilot:import', ['--batch' => 'domain-a', '--step' => 2])->assertSuccessful();
        $before = DB::table('item_translations')->orderBy('id')->get()->toJson();

        $this->artisan('pilot:import', ['--batch' => 'domain-a', '--step' => 2])->assertSuccessful();

        $this->assertSame($before, DB::table('item_translations')->orderBy('id')->get()->toJson());
        $this->assertSame(1, Item::where('code', 'A-01-001')->value('version'));
    }

    /** Staging on 2026-12-04: step 2 imported, pt-BR corrections applied. */
    private function seedStagingWithStep2(): void
    {
        $this->seedStaging();
        $this->importFile($this->pilotStep(2, 'domain-a'));
        app(LanguageCorrections::class)->apply($this->pilotStep(1, 'ptbr-corrections-v1')['corrections']);
    }

    private function runStep(string $batch, int $step): void
    {
        $this->artisan('pilot:import', ['--batch' => $batch, '--step' => $step])->assertSuccessful();
    }

    public function test_v2_step_2_is_the_same_as_what_was_imported(): void
    {
        // v2 says step 2 is the same rows as v1 and must not be imported again.
        // Re-running it anyway changes nothing.
        $this->seedStagingWithStep2();
        $items = Item::whereIn('code', self::CODES)->orderBy('id')->get()->toJson();

        $report = $this->importFile($this->pilotStep(2, 'domain-a'));

        $this->assertCount(10, $report['masters']['unchanged']);
        $this->assertSame($items, Item::whereIn('code', self::CODES)->orderBy('id')->get()->toJson());
    }

    public function test_v2_step_1_terminology_adds_125_records_to_the_160_already_there(): void
    {
        $this->seedStagingWithStep2();
        $this->assertSame(160, TerminologyTerm::count());
        $keys = TerminologyTerm::distinct()->pluck('term_key')->all();

        $this->runStep('domain-a', 1);

        $this->assertSame(285, TerminologyTerm::count());
        $new = TerminologyTerm::whereNotIn('term_key', $keys)->get();
        $this->assertCount(125, $new);
        $this->assertSame(25, $new->where('status', 'canonical')->count());
        $this->assertSame(100, $new->where('status', 'approved')->count());
        $this->assertSame(50, $new->where('reviewer', 'Americo Silva')->count());
        $this->assertSame(50, $new->where('reviewer', 'Yevheniia Lobas')->count());
        $this->assertSame(0, app(PilotEvidence::class)->collect('A')['counts']['terminology_duplicates']);
        $this->assertSame(285, TerminologyTerm::count());
    }

    public function test_v2_step_3_forty_approved_language_records(): void
    {
        $this->seedStagingWithStep2();
        $this->runStep('domain-a', 1);
        $this->assertSame(201, ItemTranslation::count());
        $untouched = [Item::orderBy('id')->get()->toJson(), ItemTranslation::orderBy('id')->get()->toJson()];

        $this->runStep('domain-a', 3);

        $this->assertSame(241, ItemTranslation::count());
        $records = ItemTranslation::whereHas('item', fn ($q) => $q->whereIn('code', self::CODES))->where('locale', '!=', 'en-US')->get();
        $this->assertCount(40, $records);
        foreach (['pt-BR' => ['Americo Silva', '2026-11-30'], 'es-419' => ['Americo Silva', '2026-11-30'],
            'uk-UA' => ['Yevheniia Lobas', '2026-12-04'], 'ru-UA' => ['Yevheniia Lobas', '2026-12-04']] as $locale => [$who, $when]) {
            $mine = $records->where('locale', $locale);
            $this->assertCount(10, $mine, $locale);
            foreach ($mine as $t) {
                $this->assertSame([1, 1, LanguageStatus::Approved, $who, $when],
                    [$t->version, $t->source_master_version, $t->language_status, $t->language_reviewer, $t->language_reviewed_on->toDateString()]);
            }
        }
        // Nothing that was already there changes: items, and every earlier record.
        $this->assertSame($untouched[0], Item::orderBy('id')->get()->toJson());
        $this->assertSame($untouched[1], ItemTranslation::whereIn('id', json_decode($untouched[1], true) ? array_column(json_decode($untouched[1], true), 'id') : [])->orderBy('id')->get()->toJson());

        $evidence = app(PilotEvidence::class)->collect('A', PilotEvidence::batchCodes('domain-a'));
        $this->assertSame([10, 10, 10, 10], array_column($evidence['languages'], 'approved'));
        $this->assertSame([0, 0, 0, 0], array_column($evidence['languages'], 'stale'));
    }

    public function test_a05_correction_after_steps_1_and_3(): void
    {
        $this->seedStagingWithStep2();
        $this->runStep('domain-a', 1);
        $this->runStep('domain-a', 3);
        $item = Item::where('code', 'A-05-001')->first();
        $v1 = ['uk-UA' => $item->translations()->where('locale', 'uk-UA')->sole(), 'ru-UA' => $item->translations()->where('locale', 'ru-UA')->sole()];
        $others = ItemTranslation::where(fn ($q) => $q->where('item_id', '!=', $item->id)->orWhereNotIn('locale', ['uk-UA', 'ru-UA']))->orderBy('id')->get()->toJson();
        $items = Item::orderBy('id')->get()->toJson();

        $this->artisan('pilot:import', ['--batch' => 'domain-a-a05-correction-v1', '--step' => 1])
            ->expectsOutputToContain('new version: A-05-001|uk-UA|v2')
            ->expectsOutputToContain('unchanged: pt-BR records')
            ->assertSuccessful();

        $this->assertSame(243, ItemTranslation::count());
        foreach ($v1 as $locale => $old) {
            $new = $item->translations()->where('locale', $locale)->where('version', 2)->sole();
            $this->assertStringContainsString('6', $new->options['C']);
            $this->assertNotSame($old->options['C'], $new->options['C']);
            foreach (['A', 'B', 'D'] as $label) {
                $this->assertSame($old->options[$label], $new->options[$label]);
            }
            $this->assertSame([$old->stem, $old->rationale, $old->option_rationales], [$new->stem, $new->rationale, $new->option_rationales]);
            $this->assertSame([LanguageStatus::Approved, 'Yevheniia Lobas', '2026-12-04', 1],
                [$new->language_status, $new->language_reviewer, $new->language_reviewed_on->toDateString(), $new->source_master_version]);
            $this->assertSame($old->only(['options', 'language_status']), $old->fresh()->only(['options', 'language_status']), 'version 1 stays as history');
        }
        $this->assertSame($items, Item::orderBy('id')->get()->toJson(), 'English master, key C and master_version 1 unchanged');
        $this->assertSame('C', $item->fresh()->getAttribute('key'));
        $this->assertSame($others, ItemTranslation::where(fn ($q) => $q->where('item_id', '!=', $item->id)->orWhereNotIn('locale', ['uk-UA', 'ru-UA']))->orderBy('id')->get()->toJson());

        $evidence = app(PilotEvidence::class)->collect('A', PilotEvidence::batchCodes('domain-a'));
        $this->assertSame([10, 10, 10, 10], array_column($evidence['languages'], 'current'));
        $this->assertSame([0, 0, 0, 0], array_column($evidence['languages'], 'stale'));
    }

    public function test_a05_correction_before_step_3_changes_nothing(): void
    {
        $this->seedStagingWithStep2();
        $rows = ItemTranslation::count();

        $this->artisan('pilot:import', ['--batch' => 'domain-a-a05-correction-v1', '--step' => 1])
            ->expectsOutputToContain('Import rejected')->assertFailed();

        $this->assertSame($rows, ItemTranslation::count());
    }
}
