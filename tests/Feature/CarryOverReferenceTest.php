<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\CarryOverReference;
use App\Models\DecisionCarryOver;
use App\Models\Item;
use App\Models\User;
use App\Services\FairnessDecisions;
use App\Services\ItemWorkflow;
use App\Services\TerminologyImporter;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\TestCase;

/**
 * B-02-002 and B-03-003 on staging: carry-overs written before carry-overs kept
 * the signed form. The form is cited next to them, the rows are not changed,
 * and the evidence shows the form and the full 64-character hashes.
 */
class CarryOverReferenceTest extends TestCase
{
    private const FORM = 'Flow_ExamPrep_B-02-002_B-03-003_Cited_Standards_Approve_and_Lock_SIGNED.pdf (Domain B card), signed 2026-12-17';

    /** The cited standards correction, then its carry-overs made to look like the staging rows (no reference). */
    private function seedLegacyCarryOvers(): void
    {
        $this->seedTaxonomy();
        app(TerminologyImporter::class)->import($this->pilotStep(1, 'domain-b')['terminology']);
        foreach ([2, 3] as $step) {
            $this->importFile($this->pilotStep($step, 'domain-b'));
        }
        $fairness = $this->pilotStep(1, 'fairness-f-a-b-v1')['fairness'];
        $fairness['rounds'][0]['decisions'] = array_values(array_filter($fairness['rounds'][0]['decisions'], fn ($d) => str_starts_with($d['item_code'], 'B-')));
        app(FairnessDecisions::class)->record($fairness);
        User::factory()->create(['role' => StaffRole::Admin, 'name' => 'Rômulo Oliveira', 'email' => 'romulo@example.com']);
        $this->authorizeStep('b-cited-standards-v1', 1);
        $this->artisan('pilot:import', ['--batch' => 'b-cited-standards-v1', '--step' => 1, '--by' => 'romulo@example.com'])->assertSuccessful();

        DB::table('decision_carry_overs')->update(['reference' => null]);
    }

    public function test_the_signed_form_is_cited_without_changing_the_carry_overs(): void
    {
        $this->seedLegacyCarryOvers();
        $before = DB::table('decision_carry_overs')->orderBy('id')->get()->toJson();

        $this->assertSame(0, Artisan::call('pilot:evidence', ['--domain' => 'B']));
        $this->assertStringContainsString('signed form: not cited', Artisan::output());

        $args = ['refs' => ['B-02-002', 'B-03-003'], '--reference' => self::FORM, '--by' => 'romulo@example.com'];
        $this->artisan('items:carry-over-reference', $args + ['--dry-run' => true])->expectsOutputToContain('Dry run')->assertSuccessful();
        $this->assertSame(0, CarryOverReference::count());

        $this->artisan('items:carry-over-reference', $args)->expectsOutputToContain('Signed form cited for')->assertSuccessful();
        $this->assertSame(DecisionCarryOver::count(), CarryOverReference::count());
        $this->assertSame($before, DB::table('decision_carry_overs')->orderBy('id')->get()->toJson(), 'the carry-over rows are not changed');

        $this->artisan('items:carry-over-reference', ['refs' => [(string) DecisionCarryOver::min('id')]] + $args)
            ->expectsOutputToContain('already has a cited signed form')->assertFailed();

        $this->assertSame(0, Artisan::call('pilot:evidence', ['--domain' => 'B', '--english' => true]));
        $output = Artisan::output();
        $this->assertStringContainsString('BCBA decision by Americo Silva, MS, BCBA, IBA, 2026-12-17; signed form: '.self::FORM.' (cited later by Rômulo Oliveira', $output);
        foreach (['B-02-002', 'B-03-003'] as $code) {
            $item = Item::where('code', $code)->first();
            $this->assertSame(64, strlen($item->content_hash));
            $this->assertStringContainsString($item->content_hash, $output, "{$code}: full content_hash");
            $this->assertStringContainsString($item->textSha256(), $output, "{$code}: full text_sha256");

            $this->actingAs(User::where('email', 'romulo@example.com')->first())->get(route('staff.items.show', $code))
                ->assertSee('signed form: '.self::FORM.' (cited later by Rômulo Oliveira', false);
        }
    }

    public function test_a_carry_over_with_its_own_reference_is_refused(): void
    {
        $this->seedLegacyCarryOvers();
        $co = DecisionCarryOver::orderBy('id')->first();
        DB::table('decision_carry_overs')->where('id', $co->id)->update(['reference' => self::FORM]);

        $this->expectException(ValidationException::class);
        app(ItemWorkflow::class)->citeCarryOverReferences([$co->fresh()], User::where('email', 'romulo@example.com')->first(), self::FORM);
    }

    public function test_a_citation_is_final(): void
    {
        $this->seedLegacyCarryOvers();
        $romulo = User::where('email', 'romulo@example.com')->first();
        app(ItemWorkflow::class)->citeCarryOverReferences([DecisionCarryOver::orderBy('id')->first()], $romulo, self::FORM);
        $ref = CarryOverReference::sole();
        $row = fn () => DB::table('carry_over_references')->where('id', $ref->id);

        foreach ([fn () => $row()->update(['reference' => 'other']), fn () => $row()->update(['written_by_name' => 'Someone Else']), fn () => $row()->delete()] as $statement) {
            try {
                DB::transaction($statement);
                $this->fail('The database accepted the change.');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(self::FORM, $row()->value('reference'));

        $this->expectException(LogicException::class);
        $ref->delete();
    }

    public function test_a_generic_account_cannot_cite(): void
    {
        $this->seedLegacyCarryOvers();
        User::factory()->create(['role' => StaffRole::Admin, 'name' => 'Admin', 'email' => 'ops@example.com']);

        $this->artisan('items:carry-over-reference', ['refs' => ['B-02-002'], '--reference' => self::FORM, '--by' => 'ops@example.com'])
            ->expectsOutputToContain('does not identify a person')->assertFailed();
        $this->assertSame(0, CarryOverReference::count());
    }
}
