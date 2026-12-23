<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\FairnessReview;
use App\Models\Item;
use App\Models\ItemTranslation;
use App\Models\User;
use App\Services\FairnessDecisions;
use App\Services\MasterSourceCorrections;
use App\Services\TerminologyImporter;
use App\Support\FullRecordFingerprint;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Domain D, batch 1, all locales v2: 7 English masters and 28 rationale-only translations. */
class DomainDImportTest extends TestCase
{
    private const TEXT_SHA256 = [
        'D-01-001' => 'b301d6b7c920a9423ca3211e20c156736f38e60e3ef66732f9c033290a59c1e2',
        'D-02-001' => '18ba4cca0c6e25b6ef9cb4c8fe2dbe432979e56a347afdd9431b472f220e19a1',
        'D-03-001' => '0019e6aa09331d5927d8b2ae10ab43c3a93282bfe8d36f9bbdb743dabdcacb3c',
        'D-04-001' => 'a215e83039be301690aa186fb9734681dbcb7210b4463c041e95cf3076c8f238',
        'D-05-001' => '8e57af02ded50c0293c4ddb0af9f07d1157cf5a0ec1daaba2e4255018ef89729',
        'D-06-001' => '470ef679e89325f3529bc21b4759a42b5c0a7a772eb4c68d3bffed2a0cec37c9',
        'D-07-001' => '4e0461725c51c5ff7f923e530418f7cbadd6b6a7bb1aa06f16121c27a623725c',
    ];

    public function test_steps_2_and_3_import_the_masters_and_rationale_only_translations(): void
    {
        $this->seedTaxonomy();
        app(TerminologyImporter::class)->import(array_map(fn ($f) => $this->readJson($f), glob(config('examprep.terminology.path').'/*.json')));

        $this->artisan('pilot:import', ['--batch' => 'domain-d', '--step' => 2])->assertSuccessful();
        $this->artisan('pilot:import', ['--batch' => 'domain-d', '--step' => 3])->assertSuccessful();

        $items = Item::whereIn('code', array_keys(self::TEXT_SHA256))->with('translations', 'domain', 'task', 'fairnessReviews', 'ipClearances')->get()->keyBy('code');
        $this->assertCount(7, $items);
        $this->assertSame(['A' => 2, 'B' => 2, 'C' => 2, 'D' => 1], $items->countBy(fn ($i) => $i->getAttribute('key'))->sortKeys()->all());

        foreach ($items as $code => $item) {
            $this->assertSame(self::TEXT_SHA256[$code], $item->textSha256(), $code);
            $this->assertSame('D.'.(int) substr($code, 2, 2), $item->task->code);
            $this->assertSame(1, $item->master_version);
            $this->assertSame('draft', $item->status->value);
            $this->assertSame('pending', $item->reviewState()['ip']);
            $this->assertSame('pending', $item->reviewState()['fairness']);
            $this->assertNull($item->target_misconception);
            $this->assertSame(in_array($code, ['D-05-001', 'D-07-001'], true), $item->is_rule_dependent);
            $this->assertNull($item->cadence_months);

            $translations = $item->translations->where('locale', '!=', 'en-US');
            $this->assertCount(4, $translations);
            foreach ($translations as $t) {
                $this->assertTrue($t->isRationaleOnly(), "{$code} {$t->locale}");
                $this->assertSame('approved', $t->language_status->value);
            }
        }
        $this->assertNull($items['D-01-001']->source_ref);
        $this->assertSame('2.05', $items['D-05-001']->source_ref);
        $this->assertSame('2.07', $items['D-07-001']->source_ref);
        $this->assertSame(28, ItemTranslation::whereIn('item_id', $items->pluck('id'))->where('locale', '!=', 'en-US')->count());
    }

    public function test_full_record_v1_matches_the_schema_test_vector(): void
    {
        $record = [
            'id' => 'D-01-001', 'version' => '1.0.1', 'task' => 'D.1', 'level' => 1,
            'claim' => 'In a stipulated contingency where the response is followed by removal of a demand, the function illustrated is escape.',
            'stem' => 'In a fictional example, Leo screams during math tasks. Each time he screams, the adult removes the task and Leo leaves the table. Across sessions, screaming keeps occurring in this arrangement. Which common function does this contingency illustrate?',
            'opts' => ['D' => 'Automatic reinforcement', 'A' => 'Access to attention', 'B' => 'Access to tangible items', 'C' => 'Escape from demands'],
            'key' => 'C',
            'rat' => [
                'A' => 'Nothing in the contingency adds adult attention after screaming. The consequence described is removal of the task.',
                'B' => 'No item or activity is delivered after screaming. The task is taken away, not given.',
                'C' => "Screaming is followed by removal of the task, and screaming keeps occurring under that arrangement.\n That is the escape function (negative reinforcement).",
                'D' => 'The consequence is delivered by another person (the adult removes the task), so the contingency is socially mediated, not automatic.',
            ],
            'source' => 'RBT Test Content Outline (3rd ed.), D.1. Cooper, Heron, and Heward (3rd ed.), ch. 27, Functional Behavior Assessment; section "Functions of Behavior" (title verified in the book, 2026-12-11).',
            'scope' => null,
        ];

        $this->assertSame(1353, mb_strlen(FullRecordFingerprint::canonical($record)));
        $this->assertSame('9ba78379766209ae358941d074fc065770dce4fea18429dc7a073c1e2ceda4bc', FullRecordFingerprint::of($record));
    }

    public function test_a_master_that_does_not_give_its_approved_fingerprint_rejects_the_file(): void
    {
        $this->seedTaxonomy();
        $file = $this->pilotStep(2, 'domain-d');
        $file['masters'][3]['options']['B']['rationale'] .= ' Changed.';

        try {
            $this->importFile($file);
            $this->fail('Expected a rejection.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('D-04-001: computed full_record_v1', implode(' ', Arr::flatten($e->errors())));
        }
        $this->assertSame(0, Item::count());
    }

    public function test_step_5_records_yamiles_decisions_from_her_signed_packets(): void
    {
        $this->seedTaxonomy();
        $this->artisan('pilot:import', ['--batch' => 'domain-d', '--step' => 5])->assertFailed(); // items not imported yet

        $this->artisan('pilot:import', ['--batch' => 'domain-d', '--step' => 2])->assertSuccessful();
        $this->artisan('pilot:import', ['--batch' => 'domain-d', '--step' => 5])->assertSuccessful();

        $expected = [
            'D-01-001' => [1, '1.0.1', '2026-12-11', 'Flow_ExamPrep_DomainD_Fairness_Review_Packet_Yamile_FILLABLE.pdf'],
            'D-02-001' => [3, '1.2', '2026-12-12', 'Flow_ExamPrep_DomainD_Fairness_Review_2_Revised_Items_Yamile_FILLABLE.pdf'],
            'D-03-001' => [1, '1.0.1', '2026-12-11', 'Flow_ExamPrep_DomainD_Fairness_Review_Packet_Yamile_FILLABLE.pdf'],
            'D-04-001' => [2, '1.4', '2026-12-12', 'Flow_ExamPrep_DomainD_Fairness_Review_4_Revised_Items_Yamile_FILLABLE.pdf'],
            'D-05-001' => [2, '1.2', '2026-12-12', 'Flow_ExamPrep_DomainD_Fairness_Review_4_Revised_Items_Yamile_FILLABLE.pdf'],
            'D-06-001' => [1, '1.1.1', '2026-12-11', 'Flow_ExamPrep_DomainD_Fairness_Review_Packet_Yamile_FILLABLE.pdf'],
            'D-07-001' => [3, '1.6', '2026-12-12', 'Flow_ExamPrep_DomainD_Fairness_Review_2_Revised_Items_Yamile_FILLABLE.pdf'],
        ];
        foreach ($expected as $code => [$round, $version, $date, $packet]) {
            $f = Item::where('code', $code)->with('fairnessReviews', 'translations')->sole()->currentFairnessReview();
            $this->assertSame(['approve', $round, 'Yamile Diaz Yut', $date, $version, true, $packet],
                [$f->decision, $f->round, $f->reviewer, $f->reviewed_on->toDateString(), $f->english_version, $f->independence_confirmed, $f->packet], $code);
            $this->assertSame(array_fill_keys(array_keys(FairnessReview::CHECKS), 'ok'), $f->checks);
        }

        // Earlier rounds are history: decisions on texts that never reached staging.
        $history = FairnessReview::whereNull('master_version')->get();
        $this->assertCount(6, $history);
        $this->assertSame(['revise'], $history->pluck('decision')->unique()->values()->all());
        $this->assertSame(13, FairnessReview::count());
    }

    public function test_a_packet_fingerprint_that_is_not_in_the_lock_note_is_refused(): void
    {
        $this->seedTaxonomy();
        $this->artisan('pilot:import', ['--batch' => 'domain-d', '--step' => 2])->assertSuccessful();
        $file = $this->pilotStep(5, 'domain-d')['fairness'];
        $file['rounds'][0]['decisions'][0]['fingerprint'] = '000000000000';

        $this->expectException(ValidationException::class);
        app(FairnessDecisions::class)->record($file);
    }

    public function test_the_signed_lock_record_shows_bcba_approved_for_every_d_item(): void
    {
        $this->seedTaxonomy();
        $this->artisan('pilot:import', ['--batch' => 'domain-d', '--step' => 2])->assertSuccessful();

        $references = [
            'D-01-001' => 'Flow_ABA_Exam_Prep_DomainD_Final_Lock_SIGNED.pdf, signed 2026-12-11',
            'D-02-001' => 'Flow_ExamPrep_DomainD_D02_D07_Approve_and_Lock_SIGNED.pdf, signed 2026-12-12',
            'D-03-001' => 'Flow_ABA_Exam_Prep_DomainD_Final_Lock_SIGNED.pdf, signed 2026-12-11',
            'D-04-001' => 'Flow_ExamPrep_DomainD_D02_D04_D05_Approve_and_Lock_FILLABLE.pdf, signed 2026-12-11',
            'D-05-001' => 'Flow_ExamPrep_DomainD_D02_D04_D05_Approve_and_Lock_FILLABLE.pdf, signed 2026-12-11',
            'D-06-001' => 'Flow_ABA_Exam_Prep_DomainD_Final_Lock_SIGNED.pdf, signed 2026-12-11',
            'D-07-001' => 'Flow_ExamPrep_DomainD_D02_D07_Approve_and_Lock_SIGNED.pdf, signed 2026-12-12',
        ];
        foreach ($references as $code => $reference) {
            $item = Item::where('code', $code)->with('translations', 'fairnessReviews', 'ipClearances')->sole();
            $this->assertSame('approve', $item->reviewState()['bcba'], $code);
            $this->assertSame($reference, $item->reviewState()['bcba_reference'], $code);
        }

        // A change to the text takes the approval away.
        $en = Item::where('code', 'D-01-001')->sole()->translations()->where('locale', 'en-US')->sole();
        $en->update(['rationale' => $en->rationale.' Changed.']);
        $this->assertSame('pending', Item::where('code', 'D-01-001')->with('translations')->sole()->reviewState()['bcba']);
    }

    /** Staging imported D with "RBT Ethics Code (2.0) 2.05/2.07": the format correction, dry run first. */
    private function importOldFormat(): void
    {
        $this->seedTaxonomy();
        $file = $this->pilotStep(2, 'domain-d');
        foreach ($file['masters'] as &$m) {
            if ($m['source_standard']) {
                $m['source_standard'] = 'RBT Ethics Code (2.0) '.$m['source_standard'];
            }
        }
        $this->importFile($file);
        $this->importFile($this->pilotStep(3, 'domain-d'));
        app(FairnessDecisions::class)->record($this->pilotStep(5, 'domain-d')['fairness']);
    }

    public function test_the_signed_format_correction_runs_after_its_dry_run(): void
    {
        $this->importOldFormat();
        User::factory()->role(StaffRole::Admin)->create(['name' => 'Ana Costa', 'email' => 'ana.costa@example.com']);
        $form = 'Flow_ExamPrep_DomainD_D05_D07_Source_Standard_Format_Approve_SIGNED.pdf';

        $this->artisan('pilot:import', ['--batch' => 'domain-d-format-v1', '--step' => 1, '--dry-run' => true, '--by' => 'ana.costa@example.com'])
            ->expectsOutputToContain('D-05-001: master_version 1 → 2')->doesntExpectOutputToContain('dry run only')->assertSuccessful();
        $this->assertSame('RBT Ethics Code (2.0) 2.05', Item::where('code', 'D-05-001')->value('source_ref'));

        // Without the written authorization of the dry run, the real run writes nothing.
        $this->artisan('pilot:import', ['--batch' => 'domain-d-format-v1', '--step' => 1, '--by' => 'ana.costa@example.com'])
            ->expectsOutputToContain('Not written: this step needs the written authorization')->assertFailed();
        $this->assertSame('RBT Ethics Code (2.0) 2.05', Item::where('code', 'D-05-001')->value('source_ref'));

        $this->authorizeStep('domain-d-format-v1', 1);
        $this->artisan('pilot:import', ['--batch' => 'domain-d-format-v1', '--step' => 1, '--by' => 'ana.costa@example.com'])
            ->expectsOutputToContain('real run authorized by Americo Silva, MS, BCBA, IBA, 2026-12-23')->assertSuccessful();

        foreach (['D-05-001' => '2.05', 'D-07-001' => '2.07'] as $code => $standard) {
            $item = Item::where('code', $code)->with('carryOvers')->sole();
            $this->assertSame([$standard, 2], [$item->source_ref, $item->master_version]);
            $carry = $item->carryOvers->where('to_master_version', 2)->first();
            $this->assertSame(["{$form}, signed 2026-12-22", 'Americo Silva, MS, BCBA, IBA', 'Ana Costa'],
                [$carry->reference, $carry->decided_by, $carry->recorded_by_name]);
        }

        // A second run finds nothing to correct, with or without the authorization.
        $this->artisan('pilot:import', ['--batch' => 'domain-d-format-v1', '--step' => 1, '--by' => 'ana.costa@example.com'])->assertSuccessful();
        $this->assertSame(2, Item::where('code', 'D-05-001')->value('master_version'));
    }

    public function test_a_pending_bcba_decision_allows_a_dry_run_only(): void
    {
        $this->importOldFormat();
        $file = $this->pilotStep(1, 'domain-d-format-v1')['master_source_corrections'];
        foreach ($file['corrections'] as &$row) {
            $row['approval_pending'] = true;
            $row['approved_on'] = null;
        }
        unset($row);

        try {
            app(MasterSourceCorrections::class)->apply($file);
            $this->fail('A pending BCBA decision must not be written.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('approval_pending', json_encode($e->errors()));
        }
        $this->assertSame('RBT Ethics Code (2.0) 2.05', Item::where('code', 'D-05-001')->value('source_ref'));
    }

    public function test_the_format_correction_keeps_fairness_and_translations_although_explanations_cite_the_standard(): void
    {
        $this->importOldFormat();
        $file = $this->pilotStep(1, 'domain-d-format-v1')['master_source_corrections'];
        $text = Item::where('code', 'D-05-001')->with('translations')->sole()->textSha256();

        app(MasterSourceCorrections::class)->apply($file);

        foreach (['D-05-001' => '2.05', 'D-07-001' => '2.07'] as $code => $standard) {
            $item = Item::where('code', $code)->with('domain', 'task', 'translations', 'fairnessReviews', 'ipClearances', 'carryOvers')->sole();
            $this->assertSame([$standard, 2], [$item->source_ref, $item->master_version]);
            $this->assertNotNull($item->currentFairnessReview());
            $this->assertSame('approve', $item->reviewState()['bcba']);
            foreach ($item->currentTranslations()->reject(fn ($t) => $t->locale === 'en-US') as $t) {
                $this->assertSame(['approved', 2], [$t->language_status->value, $t->source_master_version]);
            }
        }
        $this->assertSame($text, Item::where('code', 'D-05-001')->with('translations')->sole()->textSha256());
    }

    public function test_a_staging_with_the_corrected_file_has_nothing_to_correct(): void
    {
        $this->seedTaxonomy();
        $this->importFile($this->pilotStep(2, 'domain-d'));
        $this->importFile($this->pilotStep(3, 'domain-d'));

        $report = app(MasterSourceCorrections::class)->apply($this->pilotStep(1, 'domain-d-format-v1')['master_source_corrections']);

        $this->assertSame(['D-05-001', 'D-07-001'], $report['unchanged']);
        $this->assertSame(1, Item::where('code', 'D-05-001')->value('master_version'));
    }
}
