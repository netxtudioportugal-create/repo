<?php

namespace Tests\Feature;

use App\Enums\ItemStatus;
use App\Enums\LanguageStatus;
use App\Enums\StaffRole;
use App\Models\FairnessReview;
use App\Models\IpClearance;
use App\Models\Item;
use App\Models\ItemTranslation;
use App\Models\User;
use App\Services\FairnessDecisions;
use App\Services\LanguageCorrections;
use App\Services\TerminologyImporter;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Domain C, batch 1, single import file v1, in the order of its "Import order"
 * sheet: step 2 (11 English masters), step 3 (44 rationale-only language
 * records, Mirror Mode), step 4 (retire C-01 and C-02) and step 5 (Yamile's
 * fairness decisions). No IP decision is recorded for these items.
 */
class DomainCImportTest extends TestCase
{
    private const CODES = ['C-01-001', 'C-02-001', 'C-03-001', 'C-04-001', 'C-05-001', 'C-06-001', 'C-07-001', 'C-08-001', 'C-09-001', 'C-10-001', 'C-11-001'];

    private const LOCALES = ['pt-BR', 'es-419', 'uk-UA', 'ru-UA'];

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
        // As in staging: the ten prototypes are retired (their records stay).
        Item::whereIn('code', ['A-01', 'A-02', 'B-01', 'B-02', 'C-01', 'C-02', 'D-01', 'D-02', 'E-01', 'E-02'])->update(['status' => 'retired']);
    }

    /** Staging after steps 2 and 3. */
    private function seedThroughStep3(): void
    {
        $this->seedStaging();
        $this->importFile($this->pilotStep(2, 'domain-c'));
        $this->importFile($this->pilotStep(3, 'domain-c'));
    }

    private function record(string $code, string $locale): ItemTranslation
    {
        return Item::where('code', $code)->first()->translations()->where('locale', $locale)->orderByDesc('version')->first();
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

    public function test_step_3_forty_four_rationale_only_records(): void
    {
        $this->seedStaging();
        $this->importFile($this->pilotStep(2, 'domain-c'));
        $before = [DB::table('items')->orderBy('id')->get()->toJson(), DB::table('item_translations')->orderBy('id')->get()->toJson()];
        $file = $this->pilotStep(3, 'domain-c');

        $this->artisan('pilot:import', ['--batch' => 'domain-c', '--step' => 3])->assertSuccessful();

        // 254 + 44 = 298; nothing that was there before changed.
        $this->assertSame([53, 298], [Item::count(), ItemTranslation::count()]);
        $this->assertSame($before[0], DB::table('items')->orderBy('id')->get()->toJson());
        $this->assertSame($before[1], DB::table('item_translations')->where('id', '<=', json_decode($before[1], true)[253]['id'])->orderBy('id')->get()->toJson());

        $new = ItemTranslation::whereHas('item', fn ($q) => $q->whereIn('code', self::CODES))->where('locale', '!=', 'en-US')->get();
        $this->assertCount(44, $new);
        $this->assertSame([LanguageStatus::Approved], $new->pluck('language_status')->unique()->values()->all(), 'all approved, 0 stale');
        $this->assertSame(['Americo Silva 2026-12-04', 'Yevheniia Lobas 2026-12-08'], $new->map(fn ($t) => $t->language_reviewer.' '.$t->language_reviewed_on->toDateString())->unique()->sort()->values()->all());

        // Per translated locale: 32 + 11 = 43 items in use with a current record
        // (the retired prototypes keep theirs, outside this count).
        foreach (self::LOCALES as $locale) {
            $this->assertSame(43, ItemTranslation::where('locale', $locale)
                ->whereHas('item', fn ($q) => $q->where('status', '!=', 'retired'))->distinct()->count('item_id'), $locale);
        }

        // Stem and options stay blank (never filled with English); the rationales are the file's.
        foreach ($file['languages'] as $row) {
            $t = $this->record($row['item_code'], $row['locale']);
            $key = $t->item->getAttribute('key');
            $this->assertSame([null, null, true], [$t->stem, $t->options, $t->isRationaleOnly()], "{$row['item_code']} {$row['locale']}");
            $this->assertSame($row['options'][$key]['rationale'], $t->rationale);
            $this->assertSame(collect($row['options'])->except($key)->map(fn ($o) => $o['rationale'])->all(), $t->option_rationales);
        }

        $this->assertSame(0, IpClearance::count(), 'no IP decision for these items');
        $this->assertSame(0, DB::table('item_translations')->select('item_id', 'locale', 'version')->groupBy('item_id', 'locale', 'version')->havingRaw('count(*) > 1')->count());

        // Re-running step 3 changes nothing.
        $after = DB::table('item_translations')->orderBy('id')->get()->toJson();
        $report = $this->importFile($file);
        $this->assertSame([0, 44], [count($report['languages']['created']), count($report['languages']['unchanged'])]);
        $this->assertSame($after, DB::table('item_translations')->orderBy('id')->get()->toJson());
    }

    public function test_rationale_only_record_shows_the_english_question_with_translated_rationales(): void
    {
        $this->seedThroughStep3();
        $item = Item::where('code', 'C-01-001')->with('translations')->first();
        $english = $this->record('C-01-001', 'en-US');
        $pt = $this->record('C-01-001', 'pt-BR');

        [$content, $fallback] = $item->contentFor('pt-BR');

        $this->assertFalse($fallback, 'the rationales are translated, so this is not the pending fallback');
        $this->assertTrue($content->questionInEnglish);
        $this->assertSame([$english->stem, $english->options], [$content->stem, $content->options]);
        $this->assertSame([$pt->rationale, $pt->option_rationales], [$content->rationale, $content->option_rationales]);
        $this->assertNull($this->record('C-01-001', 'pt-BR')->stem, 'the stored record stays rationale-only');

        $admin = User::factory()->role(StaffRole::Admin)->create();
        $this->actingAs($admin)->get(route('staff.items.preview', ['C-01-001', 'locale' => 'pt-BR', 'reveal' => 1]))
            ->assertOk()
            ->assertSee('<p class="stem" lang="en-US">', false)
            ->assertSee('<ul class="opts" lang="en-US">', false)
            ->assertSee($english->stem)
            ->assertSee($english->options['B'])
            ->assertSee($pt->rationale)
            ->assertDontSee($english->rationale)
            ->assertDontSee(trans('app.pending', [], 'pt-BR'));

        $this->actingAs($admin)->get(route('staff.items.show', 'C-01-001'))
            ->assertOk()
            ->assertSee('Rationales only (Mirror Mode)')
            ->assertSee($pt->rationale);
    }

    public function test_a_new_master_turns_rationale_only_records_stale_and_english_is_shown(): void
    {
        $this->seedThroughStep3();
        $file = $this->pilotStep(2, 'domain-c');
        $i = array_search('C-05-001', array_column($file['masters'], 'item_code'), true);
        $file['masters'][$i]['stem'] .= ' (revised)';
        $file['masters'][$i]['master_version'] = 2;

        $report = $this->importFile($file);

        $this->assertCount(4, $report['stale']);
        [$content, $fallback] = Item::where('code', 'C-05-001')->with('translations')->first()->contentFor('uk-UA');
        $this->assertTrue($fallback);
        $this->assertFalse($content->questionInEnglish);
        $this->assertStringEndsWith('(revised)', $content->stem);
        $this->assertSame($this->record('C-05-001', 'en-US')->rationale, $content->rationale, 'stale rationales are not shown');
    }

    public function test_a_partly_blank_language_row_is_refused_and_nothing_is_written(): void
    {
        $this->seedStaging();
        $this->importFile($this->pilotStep(2, 'domain-c'));
        $rows = ItemTranslation::count();

        foreach ([
            fn (array &$f) => $f['languages'][0]['options']['A']['text'] = 'Reforçamento positivo',
            fn (array &$f) => $f['languages'][5]['stem'] = 'Um enunciado sem as opções',
        ] as $edit) {
            $file = $this->pilotStep(3, 'domain-c');
            $edit($file);
            try {
                $this->importFile($file);
                $this->fail('A partly blank row must be refused.');
            } catch (ValidationException $e) {
                $this->assertStringContainsString('leave all of them blank', implode(' ', array_merge(...array_values($e->errors()))));
            }
            $this->assertSame($rows, ItemTranslation::count());
        }

        // An English master still needs its stem and options.
        $file = $this->pilotStep(2, 'domain-c');
        $file['masters'][0]['stem'] = null;
        $this->expectException(ValidationException::class);
        $this->importFile($file);
    }

    public function test_corrections_change_only_rationales_of_a_rationale_only_record(): void
    {
        $this->seedThroughStep3();
        $pt = $this->record('C-01-001', 'pt-BR');
        $row = [
            'row' => 1, 'item_code' => 'C-01-001', 'locale' => 'pt-BR', 'is_key' => false,
            'current_version' => 1, 'new_version' => 2,
            'language_status' => 'approved', 'language_reviewer' => 'Americo Silva', 'language_reviewed_on' => '2026-12-10',
        ];

        try {
            app(LanguageCorrections::class)->apply(['text_changes' => [$row + ['field' => 'stem', 'option' => null, 'current_text' => 'Enunciado atual', 'new_text' => 'Enunciado traduzido']]]);
            $this->fail('A stem must not be added to a rationale-only record.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Mirror Mode', implode(' ', array_merge(...array_values($e->errors()))));
        }
        $this->assertSame(1, $this->record('C-01-001', 'pt-BR')->version);

        $report = app(LanguageCorrections::class)->apply(['text_changes' => [$row + [
            'field' => 'option_rationale', 'option' => 'A', 'current_text' => $pt->option_rationales['A'], 'new_text' => $pt->option_rationales['A'].' (corrigido)',
        ]]]);

        $this->assertSame(['C-01-001|pt-BR|v2'], $report['versions']['created']);
        $v2 = $this->record('C-01-001', 'pt-BR');
        $this->assertSame([2, null, null, true], [$v2->version, $v2->stem, $v2->options, $v2->isRationaleOnly()]);
        $this->assertStringEndsWith('(corrigido)', $v2->option_rationales['A']);
    }

    public function test_step_4_retires_the_two_prototypes_only(): void
    {
        $this->seedThroughStep3();
        User::factory()->role(StaffRole::Admin)->create(['email' => 'admin@example.com']);

        $this->artisan('items:retire', ['codes' => ['C-01', 'C-02'], '--by' => 'admin@example.com', '--note' => 'Prototype replaced by Domain C batch 1.'])->assertSuccessful();

        $this->assertSame(2, Item::whereIn('code', ['C-01', 'C-02'])->where('status', 'retired')->count(), 'retired, not deleted');
        $this->assertEqualsCanonicalizing(self::CODES, Item::availableTo(true)->whereHas('domain', fn ($q) => $q->where('code', 'C'))->pluck('code')->all());
        $this->assertSame(298, ItemTranslation::count());
    }

    public function test_step_5_fairness_decisions_tie_to_the_real_masters(): void
    {
        $this->seedThroughStep3();
        $before = [DB::table('items')->orderBy('id')->get()->toJson(), DB::table('item_translations')->orderBy('id')->get()->toJson()];

        $report = app(FairnessDecisions::class)->record($this->pilotStep(1, 'domain-c-fairness-v1')['fairness']);

        $this->assertCount(18, $report['recorded']);
        $current = Item::whereIn('code', self::CODES)->with('fairnessReviews')->get()->map->currentFairnessReview();
        $this->assertCount(11, $current->filter());
        $this->assertSame(['approve'], $current->pluck('decision')->unique()->values()->all());
        $this->assertSame(7, FairnessReview::whereNull('master_version')->count(), 'earlier rounds on texts that never reached staging');
        $this->assertSame($before, [DB::table('items')->orderBy('id')->get()->toJson(), DB::table('item_translations')->orderBy('id')->get()->toJson()]);
        $this->assertSame(0, IpClearance::count(), 'no IP decision for these items');
    }
}
