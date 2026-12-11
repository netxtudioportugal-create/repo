<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\FairnessReview;
use App\Models\Item;
use App\Models\User;
use App\Services\FairnessDecisions;
use App\Services\LanguageCorrections;
use App\Services\TerminologyImporter;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Yamile Diaz Yut's fairness packet of 2026-11-26: 32 items of Domains F, A
 * and B, recorded on top of staging as it is now.
 */
class FairnessFabTest extends TestCase
{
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
        Item::whereIn('code', ['A-01', 'A-02', 'B-01', 'B-02', 'C-01', 'C-02', 'D-01', 'D-02', 'E-01', 'E-02'])->update(['status' => 'retired']);
    }

    private function file(): array
    {
        return $this->pilotStep(1, 'fairness-f-a-b-v1')['fairness'];
    }

    public function test_the_file_holds_the_signed_packet(): void
    {
        $round = $this->file()['rounds'][0];

        $this->assertSame(['Yamile Diaz Yut', '2026-11-26', true], [$round['signed_by'], $round['signed_on'], $round['independence_confirmed']]);
        $this->assertCount(32, $round['decisions']);
        $this->assertSame(['approve'], array_values(array_unique(array_column($round['decisions'], 'decision'))));
        $this->assertSame(['ok'], array_values(array_unique(array_merge(...array_map(fn ($d) => array_values($d['checks']), $round['decisions'])))));
        $this->assertEquals(['F' => 14, 'A' => 10, 'B' => 8], collect($round['decisions'])->countBy(fn ($d) => $d['item_code'][0])->all());
    }

    public function test_the_32_decisions_are_recorded_against_the_english_text_in_staging(): void
    {
        $this->seedStaging();
        $before = [DB::table('items')->orderBy('id')->get()->toJson(), DB::table('item_translations')->orderBy('id')->get()->toJson()];

        $report = app(FairnessDecisions::class)->record($this->file());

        $this->assertCount(32, $report['recorded']);
        $reviews = FairnessReview::with('item')->get();
        $this->assertCount(32, $reviews);
        foreach ($reviews as $r) {
            $this->assertSame(['approve', 'Yamile Diaz Yut', '2026-11-26', 1], [$r->decision, $r->reviewer, $r->reviewed_on->toDateString(), $r->round]);
        }
        $this->assertSame('3', $reviews->firstWhere('item.code', 'F-02-001')->english_version);
        $this->assertSame('3.1', $reviews->firstWhere('item.code', 'B-03-002')->english_version);
        $this->assertSame($before, [DB::table('items')->orderBy('id')->get()->toJson(), DB::table('item_translations')->orderBy('id')->get()->toJson()]);
        $this->assertSame(0, Item::whereIn('id', $reviews->pluck('item_id'))->where('status', '!=', 'draft')->count(), 'status not changed');

        $again = app(FairnessDecisions::class)->record($this->file());
        $this->assertCount(32, $again['unchanged']);
    }

    public function test_a_different_english_text_in_staging_stops_everything(): void
    {
        $this->seedStaging();
        DB::table('item_translations')
            ->where('item_id', Item::where('code', 'F-07-001')->value('id'))->where('locale', 'en-US')
            ->update(['stem' => 'A different question.']);

        try {
            app(FairnessDecisions::class)->record($this->file());
            $this->fail('Expected a refusal.');
        } catch (ValidationException $e) {
            $this->assertSame(['F-07-001'], array_keys($e->errors()));
        }
        $this->assertSame(0, FairnessReview::count());
    }

    public function test_command_and_staff_page(): void
    {
        $this->seedStaging();

        $this->artisan('pilot:import', ['--batch' => 'fairness-f-a-b-v1', '--step' => 1])
            ->expectsOutputToContain('approve (round 1, v3.1)')
            ->expectsOutputToContain('unchanged: items and language records')
            ->assertSuccessful();

        $this->actingAs(User::factory()->create(['role' => StaffRole::Viewer]))
            ->get(route('staff.items.show', 'A-05-001'))
            ->assertSee('Round 1, English v2: Approve')
            ->assertSee('All six checks OK.');
    }

    public function test_each_decision_is_linked_to_the_current_master_of_its_item(): void
    {
        $this->seedStaging();
        app(FairnessDecisions::class)->record($this->file());

        foreach (FairnessReview::with('item')->get() as $f) {
            $item = $f->item;
            $this->assertSame([$item->master_version, $item->version, $item->content_hash], [$f->master_version, $f->item_version, $f->content_hash], $item->code);
            $this->assertTrue($f->coversCurrentMaster($item), $item->code);
        }
        // A and B masters are master_version 1 in staging; the packet's own text label is kept apart.
        $b032 = FairnessReview::whereHas('item', fn ($q) => $q->where('code', 'B-03-002'))->sole();
        $this->assertSame([1, '3.1'], [$b032->master_version, $b032->english_version]);
    }

    public function test_a_changed_master_needs_a_new_decision_and_only_that_item_goes_back(): void
    {
        $this->seedStaging();
        app(FairnessDecisions::class)->record($this->file());

        // A later text change of A-05-001: master_version 2, as the import rules require.
        $file = $this->pilotStep(2, 'domain-a');
        $file['masters'] = array_values(array_filter($file['masters'], fn ($m) => $m['item_code'] === 'A-05-001'));
        $file['masters'][0]['stem'] .= ' (revised)';
        $file['masters'][0]['master_version'] = 2;
        $file['step'] = 4;
        $this->importFile($file);

        $changed = Item::where('code', 'A-05-001')->with('fairnessReviews')->first();
        $this->assertSame(2, $changed->master_version);
        $this->assertNull($changed->currentFairnessReview(), 'the old decision does not carry over');
        $old = $changed->fairnessReviews->sole();
        $this->assertSame([1, 'approve'], [$old->master_version, $old->decision], 'the old decision stays, on master version 1');
        $this->assertFalse($old->coversCurrentMaster($changed));

        $others = Item::whereIn('id', FairnessReview::pluck('item_id'))->where('code', '!=', 'A-05-001')->with('fairnessReviews')->get();
        $this->assertCount(31, $others);
        foreach ($others as $item) {
            $this->assertNotNull($item->currentFairnessReview(), "{$item->code} keeps its decision");
        }

        // Re-running the old packet does not re-approve the new text.
        try {
            app(FairnessDecisions::class)->record($this->file());
            $this->fail('Expected a refusal.');
        } catch (ValidationException $e) {
            $this->assertSame(['A-05-001'], array_keys($e->errors()));
        }
        $this->assertNull(Item::where('code', 'A-05-001')->with('fairnessReviews')->first()->currentFairnessReview());

        $this->artisan('pilot:evidence', ['--domain' => 'A'])->expectsOutputToContain('needed: master changed')->assertSuccessful();
        $this->actingAs(User::factory()->create(['role' => StaffRole::Viewer]))
            ->get(route('staff.items.show', 'A-05-001'))
            ->assertSee('Fairness review needed: no decision on master version 2')
            ->assertSee('earlier master; does not cover the current text');
    }
}
