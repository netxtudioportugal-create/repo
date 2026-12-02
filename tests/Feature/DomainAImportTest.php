<?php

namespace Tests\Feature;

use App\Enums\ItemStatus;
use App\Models\Item;
use App\Models\ItemTranslation;
use App\Models\TerminologyTerm;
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

    public function test_rerunning_step_2_changes_nothing_and_only_step_2_exists(): void
    {
        $this->seedStaging();
        $this->artisan('pilot:import', ['--batch' => 'domain-a', '--step' => 2])->assertSuccessful();
        $before = DB::table('item_translations')->orderBy('id')->get()->toJson();

        $this->artisan('pilot:import', ['--batch' => 'domain-a', '--step' => 2])->assertSuccessful();

        $this->assertSame($before, DB::table('item_translations')->orderBy('id')->get()->toJson());
        $this->assertSame(1, Item::where('code', 'A-01-001')->value('version'));
        $this->artisan('pilot:import', ['--batch' => 'domain-a', '--step' => 1])->assertFailed();
        $this->artisan('pilot:import', ['--batch' => 'domain-a', '--step' => 3])->assertFailed();
    }
}
