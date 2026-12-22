<?php

namespace Tests\Feature;

use App\Models\DecisionCarryOver;
use App\Models\FairnessReview;
use App\Models\IpClearance;
use App\Models\Item;
use App\Enums\StaffRole;
use App\Models\ItemTranslation;
use App\Models\User;
use App\Services\FairnessDecisions;
use App\Services\MasterSourceCorrections;
use App\Services\TerminologyImporter;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** B-02-002 and B-03-003: cited standards corrected (BCBA, 2026-12-17), candidate text unchanged. */
class CitedStandardsCorrectionTest extends TestCase
{
    private const CODES = ['B-02-002', 'B-03-003'];

    private function seedB(): void
    {
        $this->seedTaxonomy();
        app(TerminologyImporter::class)->import($this->pilotStep(1, 'domain-b')['terminology']);
        foreach ([2, 3] as $step) {
            $this->importFile($this->pilotStep($step, 'domain-b'));
        }
        $fairness = $this->pilotStep(1, 'fairness-f-a-b-v1')['fairness'];
        $fairness['rounds'][0]['decisions'] = array_values(array_filter($fairness['rounds'][0]['decisions'], fn ($d) => str_starts_with($d['item_code'], 'B-')));
        app(FairnessDecisions::class)->record($fairness);
        User::factory()->create(['role' => StaffRole::Admin, 'name' => 'Ana Costa', 'email' => 'ana.costa@example.com']);
    }

    public function test_carry_overs_need_an_admin_with_a_real_name(): void
    {
        $this->seedB();
        User::factory()->create(['role' => StaffRole::Admin, 'name' => 'Admin', 'email' => 'admin@example.com']);

        $this->authorizeStep('b-cited-standards-v1', 1);
        $this->artisan('pilot:import', ['--batch' => 'b-cited-standards-v1', '--step' => 1])
            ->expectsOutputToContain('Import rejected')->assertFailed();
        $this->authorizeStep('b-cited-standards-v1', 1);
        $this->artisan('pilot:import', ['--batch' => 'b-cited-standards-v1', '--step' => 1, '--by' => 'admin@example.com'])
            ->expectsOutputToContain('Import rejected')->assertFailed();

        $this->assertSame(0, DecisionCarryOver::count());
        $this->assertSame(1, $this->item('B-02-002')->master_version);
    }

    private function item(string $code): Item
    {
        return Item::where('code', $code)->with('domain', 'task', 'translations', 'fairnessReviews', 'ipClearances', 'carryOvers')->sole();
    }

    public function test_dry_run_writes_nothing(): void
    {
        $this->seedB();
        $before = [DB::table('items')->orderBy('id')->get()->toJson(), DB::table('item_translations')->orderBy('id')->get()->toJson()];

        $this->artisan('pilot:import', ['--batch' => 'b-cited-standards-v1', '--step' => 1, '--dry-run' => true, '--by' => 'ana.costa@example.com'])
            ->expectsOutputToContain('B-02-002: master_version 1 → 2, content revision 1 → 2')
            ->expectsOutputToContain('(unchanged)')
            ->assertSuccessful();

        $this->assertSame($before, [DB::table('items')->orderBy('id')->get()->toJson(), DB::table('item_translations')->orderBy('id')->get()->toJson()]);
        $this->assertSame(0, DecisionCarryOver::count());
    }

    public function test_the_correction_keeps_fairness_and_translations_as_carry_overs(): void
    {
        $this->seedB();
        $text = collect(self::CODES)->mapWithKeys(fn ($c) => [$c => $this->item($c)->textSha256()]);

        $this->authorizeStep('b-cited-standards-v1', 1);
        $this->artisan('pilot:import', ['--batch' => 'b-cited-standards-v1', '--step' => 1, '--by' => 'ana.costa@example.com'])->assertSuccessful();

        foreach (self::CODES as $code) {
            $item = $this->item($code);
            $this->assertSame([2, 2, '1.03; 2.06', '2026-12-17'], [$item->master_version, $item->version, $item->source_ref, $item->source_checked_on->toDateString()]);
            $this->assertSame($text[$code], $item->textSha256(), 'candidate text unchanged');
            $this->assertSame('draft', $item->status->value);
            $this->assertSame('pending', $item->reviewState()['ip']);

            $f = $item->currentFairnessReview();
            $this->assertSame(['approve', 1, 'Yamile Diaz Yut', 1], [$f->decision, $f->round, $f->reviewer, $f->master_version], 'the decision itself is not changed');
            $co = $item->fairnessCarryOver($f);
            $this->assertSame([1, 2, 'Americo Silva, MS, BCBA, IBA', '2026-12-17'], [$co->from_master_version, $co->to_master_version, $co->decided_by, $co->decided_on->toDateString()]);
            $this->assertSame('Flow_ExamPrep_B-02-002_B-03-003_Cited_Standards_Approve_and_Lock_SIGNED.pdf (Domain B card), signed 2026-12-17', $co->reference);
            $this->assertSame(['Ana Costa', User::where('email', 'ana.costa@example.com')->value('id')], [$co->recorded_by_name, $co->recorded_by]);
            $this->actingAs(User::where('email', 'ana.costa@example.com')->first())->get(route('staff.items.show', $code))
                ->assertSee('Approve_and_Lock_SIGNED.pdf (Domain B card)')->assertSee('Recorded by Ana Costa');

            foreach ($item->currentTranslations()->reject(fn ($t) => $t->locale === 'en-US') as $t) {
                $this->assertSame('approved', $t->language_status->value);
                $this->assertSame(2, $t->source_master_version);
                $this->assertSame(1, $t->version);
            }
            $this->assertSame(4, $item->carryOvers->where('kind', 'translation')->count());
        }
        $this->assertSame(0, IpClearance::count());
        $this->assertSame(8, FairnessReview::count(), 'no new fairness decision');

        // Re-run: nothing to do.
        $this->authorizeStep('b-cited-standards-v1', 1);
        $this->artisan('pilot:import', ['--batch' => 'b-cited-standards-v1', '--step' => 1, '--by' => 'ana.costa@example.com'])->expectsOutputToContain('already applied')->assertSuccessful();
        $this->assertSame(10, DecisionCarryOver::count());
    }

    public function test_a_lock_note_applied_before_is_replaced_without_a_new_version(): void
    {
        $this->seedB();
        $file = $this->pilotStep(1, 'b-cited-standards-v1')['master_source_corrections'];
        $earlier = $file;
        foreach ($earlier['corrections'] as &$row) {
            $row['lock_note'] = $row['replaces_lock_note'][0];
        }
        unset($row);
        app(MasterSourceCorrections::class)->apply($earlier);
        $before = collect(self::CODES)->mapWithKeys(fn ($c) => [$c => [$this->item($c)->master_version, $this->item($c)->version, $this->item($c)->content_hash]]);
        $carried = DecisionCarryOver::count();

        $report = app(MasterSourceCorrections::class)->apply($file);

        $this->assertCount(2, $report['lock_notes']);
        foreach (self::CODES as $code) {
            $item = $this->item($code);
            $this->assertSame($before[$code], [$item->master_version, $item->version, $item->content_hash], 'no new version');
            $this->assertStringContainsString('Approve_and_Lock_SIGNED.pdf (Domain B card)', $item->translations->firstWhere('locale', 'en-US')->language_notes);
            $this->assertStringContainsString('Was: "English v3.1 LOCKED', $item->statusChanges()->first()->note);
        }
        $this->assertSame($carried, DecisionCarryOver::count());

        // Again: nothing to do.
        $this->assertSame(self::CODES, app(MasterSourceCorrections::class)->apply($file)['unchanged']);
    }

    public function test_a_different_text_hash_stops_everything(): void
    {
        $this->seedB();
        $file = $this->pilotStep(1, 'b-cited-standards-v1')['master_source_corrections'];
        $file['corrections'][1]['text_sha256'] = str_repeat('0', 64);

        try {
            app(MasterSourceCorrections::class)->apply($file);
            $this->fail('Expected a rejection.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('B-03-003', $e->errors());
        }
        $this->assertSame(1, $this->item('B-02-002')->master_version, 'all or nothing');
    }

    public function test_language_records_whose_explanations_cite_a_standard_are_not_carried(): void
    {
        $this->seedB();
        $t = ItemTranslation::whereHas('item', fn ($q) => $q->where('code', 'B-02-002'))->where('locale', 'pt-BR')->sole();
        DB::table('item_translations')->where('id', $t->id)->update(['rationale' => $t->rationale.' Ver 2.06.']);

        $this->expectException(ValidationException::class);
        app(MasterSourceCorrections::class)->apply($this->pilotStep(1, 'b-cited-standards-v1')['master_source_corrections']);
    }
}
