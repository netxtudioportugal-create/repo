<?php

namespace Tests\Feature;

use App\Models\FairnessReview;
use App\Models\Item;
use App\Models\ItemSourceRevision;
use App\Models\ItemTranslation;
use App\Services\EnglishLockNotes;
use App\Services\FairnessDecisions;
use App\Services\LanguageCorrections;
use App\Services\SourceRevisions;
use App\Services\TerminologyImporter;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Ethics update v3 (steps 7, 8, 9) and v3.1 (step 11) on Domain F, and the
 * English lock notes of the other 10 Domain F masters, applied on top of
 * staging as it is: Ethics 3 to 6, Domain B, pt-BR corrections, fairness
 * F/A/B recorded.
 */
class EthicsUpdateV3Test extends TestCase
{
    private const NEW = ['F-02-001' => 4, 'F-05-002' => 3, 'F-06-001-R' => 2, 'F-08-003' => 3];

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
        app(LanguageCorrections::class)->apply($this->pilotStep(1, 'ptbr-corrections-v1')['corrections']);
        // Domain A items are not seeded here: keep only the F and B decisions.
        $fairness = $this->pilotStep(1, 'fairness-f-a-b-v1')['fairness'];
        $fairness['rounds'][0]['decisions'] = array_values(array_filter($fairness['rounds'][0]['decisions'], fn ($d) => ! str_starts_with($d['item_code'], 'A-')));
        app(FairnessDecisions::class)->record($fairness);
    }

    private function current(string $code, string $locale): ItemTranslation
    {
        return ItemTranslation::whereHas('item', fn ($q) => $q->where('code', $code))->where('locale', $locale)->orderByDesc('version')->first();
    }

    private function item(string $code): Item
    {
        return Item::where('code', $code)->with('domain', 'task', 'translations', 'fairnessReviews', 'ipClearances')->sole();
    }

    public function test_steps_7_8_and_11_bring_the_new_masters_and_their_approved_rationales(): void
    {
        $this->seedStaging();

        $this->artisan('pilot:import', ['--batch' => 'ethics-update-v3', '--step' => 7])->assertSuccessful();
        foreach (self::NEW as $code => $version) {
            $item = $this->item($code);
            $this->assertSame($version, $item->master_version);
            $this->assertSame('draft', $item->status->value);
            $this->assertSame('pending', $item->ip_clearance);
            $this->assertNull($item->currentFairnessReview(), "{$code}: the earlier fairness decision does not cover the new master");
            preg_match('/sha256 ([0-9a-f]{12})/', $this->current($code, 'en-US')->language_notes, $m);
            $this->assertStringStartsWith($m[1], $item->textSha256(), "{$code}: lock note names the text hash");
            foreach (['pt-BR', 'es-419', 'uk-UA', 'ru-UA'] as $locale) {
                $this->assertTrue($this->current($code, $locale)->isStale(), "{$code} {$locale} stale after step 7");
            }
        }

        $this->artisan('pilot:import', ['--batch' => 'ethics-update-v3', '--step' => 8])->assertSuccessful();
        $this->artisan('pilot:import', ['--batch' => 'ethics-update-v3', '--step' => 11])->assertSuccessful();

        foreach (self::NEW as $code => $version) {
            foreach (['pt-BR', 'es-419', 'uk-UA', 'ru-UA'] as $locale) {
                $record = $this->current($code, $locale);
                $this->assertSame('approved', $record->language_status->value, "{$code} {$locale}");
                $this->assertSame($version, $record->source_master_version);
                $this->assertSame(in_array($locale, ['uk-UA', 'ru-UA'], true) || ($code === 'F-08-003' && $locale === 'pt-BR') ? 3 : 2, $record->version);
                $this->assertSame(in_array($locale, ['uk-UA', 'ru-UA'], true) ? 'Yevheniia Lobas' : 'Americo Silva, MS, BCBA, IBA', $record->language_reviewer);
            }
        }
        // Fix 1: pt-BR F-08-003 v3 keeps the 2026-11-14 hyphen fix; only rationale C changed from v2.
        $v2 = ItemTranslation::whereHas('item', fn ($q) => $q->where('code', 'F-08-003'))->where('locale', 'pt-BR')->where('version', 2)->sole();
        $v3 = $this->current('F-08-003', 'pt-BR');
        $this->assertSame(3, $v3->version);
        $this->assertSame('Dar os presentes a outras pessoas não altera o padrão repetido de aceitá-los.', $v3->option_rationales['D']);
        $this->assertSame([$v2->stem, $v2->options, $v2->option_rationales], [$v3->stem, $v3->options, $v3->option_rationales]);
        $this->assertNotSame($v2->rationale, $v3->rationale);
        $this->assertTrue($v2->isStale());
    }

    public function test_step_9_revises_source_records_without_touching_text_hashes_or_decisions(): void
    {
        $this->seedStaging();
        $codes = ['F-04-001', 'B-01-001', 'B-01-002', 'B-01-003', 'B-02-001', 'B-03-001', 'B-03-002', 'B-03-003'];
        $before = collect($codes)->mapWithKeys(fn ($c) => [$c => [($i = $this->item($c))->master_version, $i->version, $i->content_hash, $i->textSha256(), $i->status->value, $i->ip_clearance]]);
        $translations = DB::table('item_translations')->orderBy('id')->get()->toJson();
        $fairness = FairnessReview::count();

        $this->artisan('pilot:import', ['--batch' => 'ethics-update-v3', '--step' => 9, '--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, ItemSourceRevision::count());

        $this->artisan('pilot:import', ['--batch' => 'ethics-update-v3', '--step' => 9])->assertSuccessful();
        $this->assertSame(10, ItemSourceRevision::count());

        foreach ($codes as $code) {
            $i = $this->item($code);
            $this->assertSame($before[$code], [$i->master_version, $i->version, $i->content_hash, $i->textSha256(), $i->status->value, $i->ip_clearance], $code);
            $this->assertNotNull($i->currentFairnessReview(), "{$code}: fairness still covers the master");
        }
        $this->assertSame($translations, DB::table('item_translations')->orderBy('id')->get()->toJson());
        $this->assertSame($fairness, FairnessReview::count());

        $f04 = $this->item('F-04-001');
        $this->assertStringStartsWith('RBT Test Content Outline, 3rd ed., F.4 (alignment); Parsons', $f04->authority_source);
        $this->assertSame('Parsons, Rollyson, and Reid (2012); RBT TCO 3rd ed.', $f04->authority_version);
        $this->assertSame('2026-12-10', $f04->source_checked_on->toDateString());
        $rev = ItemSourceRevision::where('field', 'source_checked_on')->sole();
        $this->assertNull($rev->old_value);
        $this->assertSame('2026-12-10', $rev->new_value);
        $this->assertSame($f04->content_hash, $rev->content_hash);

        $this->actingAs(\App\Models\User::factory()->role(\App\Enums\StaffRole::Admin)->create())
            ->get(route('staff.items.show', 'F-04-001'))->assertOk()
            ->assertSee('Source record')->assertSee('source_checked_on')->assertSee('Parsons, Rollyson, and Reid (2012); RBT TCO 3rd ed.')
            ->assertSee('Domain F Rationale and Source Sign-off v2 (2026-12-10)');

        // Re-run: nothing new.
        $this->artisan('pilot:import', ['--batch' => 'ethics-update-v3', '--step' => 9])->assertSuccessful();
        $this->assertSame(10, ItemSourceRevision::count());
    }

    public function test_a_source_revision_stops_when_staging_holds_another_value(): void
    {
        $this->seedStaging();
        Item::where('code', 'B-01-001')->update(['authority_source' => 'something else']);

        try {
            app(SourceRevisions::class)->apply($this->pilotStep(9, 'ethics-update-v3')['source_revisions']);
            $this->fail('Expected a rejection.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('B-01-001|authority_source', $e->errors());
        }
        $this->assertSame(0, ItemSourceRevision::count());
        $this->assertNull(Item::where('code', 'F-04-001')->value('authority_version'));
    }

    public function test_a_text_field_cannot_be_revised_as_a_source_record(): void
    {
        $this->expectException(ValidationException::class);
        app(SourceRevisions::class)->apply(['revisions' => [[
            'item_code' => 'F-04-001', 'field' => 'source_ref', 'current_value' => null, 'new_value' => 'x', 'approved_in' => 'x', 'approved_on' => '2026-12-10',
        ]]]);
    }

    public function test_lock_notes_are_written_exactly_and_only_where_version_and_hash_match(): void
    {
        $this->seedStaging();
        $file = $this->pilotStep(1, 'domain-f-lock-notes-v1')['lock_notes'];
        $items = DB::table('items')->orderBy('id')->get()->toJson();

        // One row with a wrong hash is stopped; the others go in.
        $file['notes'][0]['text_sha256'] = str_repeat('0', 64);
        $report = app(EnglishLockNotes::class)->apply($file);
        $this->assertCount(9, $report['written']);
        $this->assertArrayHasKey('F-01-001', $report['held']);
        $this->assertNull($this->current('F-01-001', 'en-US')->language_notes);

        $this->artisan('pilot:import', ['--batch' => 'domain-f-lock-notes-v1', '--step' => 1])->assertSuccessful();
        foreach ($this->pilotStep(1, 'domain-f-lock-notes-v1')['lock_notes']['notes'] as $row) {
            $this->assertSame($row['english_lock_note'], $this->current($row['item_code'], 'en-US')->language_notes);
            $item = $this->item($row['item_code']);
            $this->assertSame($row['master_version'], $item->master_version);
        }
        $this->assertSame($items, DB::table('items')->orderBy('id')->get()->toJson());

        // A different note already there is never overwritten.
        $other = $file;
        $other['notes'] = [array_merge($this->pilotStep(1, 'domain-f-lock-notes-v1')['lock_notes']['notes'][1], ['english_lock_note' => 'another note'])];
        $this->assertArrayHasKey('F-03-001', app(EnglishLockNotes::class)->apply($other)['held']);
    }

    public function test_step_10_records_yamiles_approvals_on_the_new_masters_only(): void
    {
        $this->seedStaging();

        // Before step 7 the new masters are not in staging: nothing is recorded.
        $this->artisan('pilot:import', ['--batch' => 'ethics-update-v3', '--step' => 10])->assertFailed();
        $this->assertSame(0, FairnessReview::where('round', 2)->count());

        $this->artisan('pilot:import', ['--batch' => 'ethics-update-v3', '--step' => 7])->assertSuccessful();
        $this->artisan('pilot:import', ['--batch' => 'ethics-update-v3', '--step' => 10])->assertSuccessful();

        foreach (self::NEW as $code => $version) {
            $item = $this->item($code);
            $f = $item->currentFairnessReview();
            $this->assertNotNull($f, $code);
            $this->assertSame(['approve', 2, 'Yamile Diaz Yut', $version], [$f->decision, $f->round, $f->reviewer, $f->master_version]);
            $this->assertSame(array_fill_keys(array_keys(FairnessReview::CHECKS), 'ok'), $f->checks);
            $this->assertTrue($f->independence_confirmed);
            $this->assertSame($code === 'F-08-003' ? 'Flow_ExamPrep_F-08-003_v3_Fairness_ReReview_Yamile_SIGNED_1.pdf' : 'Flow_ExamPrep_DomainF_Fairness_ReReview_4_Items_Yamile_SIGNED.pdf', $f->packet);
            $this->assertSame($code === 'F-08-003' ? '2026-12-11' : '2026-12-10', $f->reviewed_on->toDateString());
            $this->assertSame('draft', $item->status->value);
            $this->assertSame('pending', $item->currentIpClearance()?->decision ?? 'pending');
        }

        $this->actingAs(\App\Models\User::factory()->role(\App\Enums\StaffRole::Admin)->create())
            ->get(route('staff.items.show', 'F-08-003'))->assertOk()
            ->assertSee('Yamile Diaz Yut')->assertSee('All six checks OK.');
    }

    /** Step 10 as first recorded, before the packets were attached: decision only. */
    private function decisionOnly(): array
    {
        $round = fn (string $date, array $codes) => [
            'round' => 2, 'packet' => "Fairness review packet signed by Yamile Diaz Yut on {$date}", 'signed_by' => 'Yamile Diaz Yut', 'signed_on' => $date,
            'checks_transcribed' => false, 'source_note' => 'packet not attached; decision as stated in Flow_ExamPrep_Ethics_Update_Import_v3.xlsx, sheet Import order, step 10',
            'decisions' => array_map(fn ($c) => ['item_code' => $c, 'english_version' => (string) self::NEW[$c], 'checks' => null, 'decision' => 'approve', 'note' => null], $codes),
        ];

        return ['reviewer' => 'Yamile Diaz Yut', 'rounds' => [$round('2026-12-10', ['F-02-001', 'F-05-002', 'F-06-001-R']), $round('2026-12-11', ['F-08-003'])]];
    }

    public function test_a_decision_only_round_cannot_carry_invented_checks(): void
    {
        $file = $this->decisionOnly();
        $file['rounds'][1]['decisions'][0]['checks'] = array_fill_keys(array_keys(FairnessReview::CHECKS), 'ok');

        $this->expectException(ValidationException::class);
        app(FairnessDecisions::class)->record($file);
    }

    public function test_the_signed_packet_completes_decision_only_entries_already_recorded(): void
    {
        $this->seedStaging();
        $this->artisan('pilot:import', ['--batch' => 'ethics-update-v3', '--step' => 7])->assertSuccessful();

        // As recorded by the earlier step 10 (decision only, packets not attached).
        app(FairnessDecisions::class)->record($this->decisionOnly());
        $this->assertSame(4, FairnessReview::where('round', 2)->whereNull('checks')->count());

        // The same source text pilot:import passes (both packet names, batch and step): on
        // staging this overflowed a 255-character recorded_from.
        $file = $this->pilotStep(10, 'ethics-update-v3');
        $report = app(FairnessDecisions::class)->record($file['fairness'], source: "{$file['source']} (batch ethics-update-v3, step 10)");
        $this->assertEqualsCanonicalizing(['F-02-001|round 2', 'F-05-002|round 2', 'F-06-001-R|round 2', 'F-08-003|round 2'], $report['completed']);
        $this->assertSame(0, FairnessReview::where('round', 2)->whereNull('checks')->count());
        $this->assertTrue($this->item('F-02-001')->currentFairnessReview()->independence_confirmed);
        $f08 = $this->item('F-08-003')->currentFairnessReview();
        $this->assertStringContainsString('checks transcribed from Flow_ExamPrep_F-08-003_v3_Fairness_ReReview_Yamile_SIGNED_1.pdf at ', $f08->recorded_from);
        $this->assertStringNotContainsString('4_Items', $f08->recorded_from, 'names its own packet only');
    }

    public function test_the_packet_page_for_f_08_003_is_refused_on_master_v3(): void
    {
        $this->seedStaging();
        $this->artisan('pilot:import', ['--batch' => 'ethics-update-v3', '--step' => 7])->assertSuccessful();

        // The 2026-12-10 packet printed F-08-003's master v2 explanation for C, which never reached staging.
        $file = $this->pilotStep(10, 'ethics-update-v3')['fairness'];
        $page = $file['rounds'][0]['decisions'][0];
        $english = $this->current('F-08-003', 'en-US');
        $file['rounds'] = [array_merge($file['rounds'][0], ['decisions' => [array_merge($page, [
            'item_code' => 'F-08-003', 'english_version' => '3', 'stem' => $english->stem, 'options' => $english->options,
            'option_lengths' => array_map('mb_strlen', $english->options), 'key' => 'C',
            'key_rationale' => 'Standard 1.11 addresses the pattern of gift exchange, not only the value of each individual gift.',
        ])]])];

        try {
            app(FairnessDecisions::class)->record($file);
            $this->fail('Expected a rejection.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('key explanation in the packet is not', implode(' ', $e->errors()['F-08-003']));
        }
        $this->assertSame(0, FairnessReview::where('round', 2)->count());
    }
}
