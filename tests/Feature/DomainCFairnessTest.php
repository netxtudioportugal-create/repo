<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\FairnessReview;
use App\Models\Item;
use App\Models\User;
use App\Services\FairnessDecisions;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Yamile Diaz Yut's fairness decisions on Domain C (3 signed rounds), recorded
 * after the Domain C items are in staging. The real Domain C import file has
 * not arrived yet, so these tests import stand-in masters whose English row
 * notes name the locked version, as the Domain A and B files do.
 */
class DomainCFairnessTest extends TestCase
{
    private const FINAL_VERSION = [
        'C-01-001' => '1.1', 'C-02-001' => '1.1', 'C-03-001' => '1.3', 'C-04-001' => '1.2', 'C-05-001' => '1.1', 'C-06-001' => '1.2',
        'C-07-001' => '1.2', 'C-08-001' => '1.1', 'C-09-001' => '1.1', 'C-10-001' => '1.3', 'C-11-001' => '1.1',
    ];

    private function file(): array
    {
        return $this->pilotStep(1, 'domain-c-fairness-v1')['fairness'];
    }

    /** Stand-in Domain C masters. $versions overrides the English version named in the notes. */
    private function importDomainC(array $versions = []): void
    {
        $this->seedTaxonomy();
        $fingerprints = collect($this->file()['rounds'][0]['decisions'])->pluck('fingerprint', 'item_code');
        $masters = [];
        foreach (self::FINAL_VERSION as $code => $version) {
            $version = $versions[$code] ?? $version;
            $masters[] = [
                'item_code' => $code,
                'task_code' => 'C.'.(int) substr($code, 2, 2),
                'master_version' => 1,
                'status' => 'draft',
                'language_notes' => "English v{$version} LOCKED 2026-12-04".($version === '1.1' ? ", fingerprint {$fingerprints[$code]}" : ''),
                'stem' => "Stand-in stem for {$code}.",
                'options' => [
                    'A' => ['text' => 'Option A', 'rationale' => 'Why A', 'is_key' => true, 'is_target_misconception' => false],
                    'B' => ['text' => 'Option B', 'rationale' => 'Why not B', 'is_key' => false, 'is_target_misconception' => false],
                    'C' => ['text' => 'Option C', 'rationale' => 'Why not C', 'is_key' => false, 'is_target_misconception' => false],
                    'D' => ['text' => 'Option D', 'rationale' => 'Why not D', 'is_key' => false, 'is_target_misconception' => false],
                ],
            ];
        }
        $this->importFile(['masters' => $masters, 'languages' => []]);
    }

    public function test_the_file_holds_the_signed_decisions_of_the_three_rounds(): void
    {
        $rounds = $this->file()['rounds'];

        $this->assertSame([11, 5, 2], array_map(fn ($r) => count($r['decisions']), $rounds));
        $this->assertSame(['1.1', '1.2', '1.3'], array_column($rounds, 'english_version'));
        foreach ($rounds as $r) {
            $this->assertSame(['Yamile Diaz Yut', '2026-12-04', true], [$r['signed_by'], $r['signed_on'], $r['independence_confirmed']]);
        }
        $first = collect($rounds[0]['decisions'])->countBy('decision')->all();
        $this->assertEquals(['approve' => 6, 'revise' => 5], $first);
        $this->assertEquals(['approve' => 3, 'revise' => 2], collect($rounds[1]['decisions'])->countBy('decision')->all());
        $this->assertSame(['approve' => 2], collect($rounds[2]['decisions'])->countBy('decision')->all());
    }

    public function test_all_18_decisions_are_recorded_and_every_item_ends_approved(): void
    {
        $this->importDomainC();
        $before = [DB::table('items')->orderBy('id')->get()->toJson(), DB::table('item_translations')->orderBy('id')->get()->toJson()];

        $report = app(FairnessDecisions::class)->record($this->file());

        $this->assertCount(18, $report['recorded']);
        $this->assertSame(18, FairnessReview::count());
        foreach (self::FINAL_VERSION as $code => $version) {
            $last = Item::where('code', $code)->first()->fairnessReviews->last();
            $this->assertSame(['approve', $version, 'Yamile Diaz Yut', '2026-12-04'],
                [$last->decision, $last->english_version, $last->reviewer, $last->reviewed_on->toDateString()], $code);
        }

        $c03 = Item::where('code', 'C-03-001')->first()->fairnessReviews;
        $this->assertSame([1, 2, 3], $c03->pluck('round')->all());
        $this->assertSame(['revise', 'revise', 'approve'], $c03->pluck('decision')->all());
        $this->assertSame('issue', $c03[0]->checks['length_and_form_do_not_cue_the_key']);
        $this->assertSame('issue', $c03[1]->checks['every_distractor_is_plausible']);
        $this->assertStringStartsWith('The stem lists the components in the same order', $c03[0]->note);
        $this->assertSame('e785a685f7af', $c03[0]->fingerprint);

        // Only the last round is on the text in staging; earlier rounds are history.
        $item = Item::where('code', 'C-03-001')->first();
        $this->assertSame([null, null, $item->master_version], $c03->pluck('master_version')->all());
        $this->assertSame(3, $item->currentFairnessReview()->round);

        // Status, BCBA, release and language fields are not touched.
        $this->assertSame($before, [DB::table('items')->orderBy('id')->get()->toJson(), DB::table('item_translations')->orderBy('id')->get()->toJson()]);
        $this->assertSame(['draft'], Item::where('code', 'like', 'C-%')->pluck('status')->map->value->unique()->values()->all());
    }

    public function test_running_again_changes_nothing_and_a_recorded_decision_is_never_changed(): void
    {
        $this->importDomainC();
        app(FairnessDecisions::class)->record($this->file());

        $again = app(FairnessDecisions::class)->record($this->file());
        $this->assertSame([], $again['recorded']);
        $this->assertCount(18, $again['unchanged']);

        $file = $this->file();
        $file['rounds'][0]['decisions'][0]['decision'] = 'reject';
        $file['rounds'][0]['decisions'][0]['note'] = 'Changed.';
        $this->expectException(ValidationException::class);
        app(FairnessDecisions::class)->record($file);
    }

    public function test_nothing_is_recorded_before_the_domain_c_items_exist(): void
    {
        $this->seedTaxonomy();

        try {
            app(FairnessDecisions::class)->record($this->file());
            $this->fail('Expected a refusal.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Not in staging yet: C-01-001', implode(' ', $e->errors()['items']));
        }
        $this->assertSame(0, FairnessReview::count());
        $this->artisan('pilot:import', ['--batch' => 'domain-c-fairness-v1', '--step' => 1])->expectsOutputToContain('Import rejected')->assertFailed();
    }

    public function test_nothing_is_recorded_when_staging_holds_another_english_version(): void
    {
        $this->importDomainC(['C-10-001' => '1.2']);

        try {
            app(FairnessDecisions::class)->record($this->file());
            $this->fail('Expected a refusal.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('C-10-001', $e->errors());
        }
        $this->assertSame(0, FairnessReview::count());
    }

    public function test_command_and_staff_page(): void
    {
        $this->importDomainC();

        $this->artisan('pilot:import', ['--batch' => 'domain-c-fairness-v1', '--step' => 1, '--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, FairnessReview::count());

        $this->artisan('pilot:import', ['--batch' => 'domain-c-fairness-v1', '--step' => 1])
            ->expectsOutputToContain('approve (round 3, v1.3)')
            ->expectsOutputToContain('unchanged: items and language records')
            ->assertSuccessful();

        $this->actingAs(User::factory()->create(['role' => StaffRole::Viewer]))
            ->get(route('staff.items.show', 'C-03-001'))
            ->assertSee('Round 3, English v1.3: Approve')
            ->assertSee('Issue: Every distractor is plausible.');
    }
}
