<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\BcbaApproval;
use App\Models\Item;
use App\Models\User;
use App\Services\BcbaApprovals;
use App\Services\TerminologyImporter;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** BCBA content approvals recorded from the signed forms: who decided apart from who recorded. */
class BcbaApprovalsTest extends TestCase
{
    private function seedItems(): User
    {
        $this->seedTaxonomy();
        app(TerminologyImporter::class)->import($this->pilotStep(1, 'domain-b')['terminology']);
        foreach ([2, 3] as $step) {
            $this->importFile($this->pilotStep($step, 'domain-b'));
        }
        $this->importFile($this->pilotStep(2, 'domain-d'));

        return User::factory()->role(StaffRole::Admin)->create(['name' => 'Rômulo Oliveira', 'email' => 'romulo@example.com']);
    }

    private function item(string $code): Item
    {
        return Item::where('code', $code)->with('translations', 'fairnessReviews', 'ipClearances', 'bcbaApprovals')->sole();
    }

    public function test_dry_run_writes_nothing_and_a_recorder_is_required(): void
    {
        $this->seedItems();
        $this->artisan('pilot:import', ['--batch' => 'bcba-approvals-v1', '--step' => 1])->assertFailed();
        $this->artisan('pilot:import', ['--batch' => 'bcba-approvals-v1', '--step' => 1, '--dry-run' => true, '--by' => 'romulo@example.com'])
            ->expectsOutputToContain('decided by Americo Silva, MS, BCBA, IBA; recorded by Rômulo Oliveira')->assertSuccessful();
        $this->assertSame(0, BcbaApproval::count());
    }

    public function test_approvals_name_who_decided_and_who_recorded(): void
    {
        $admin = $this->seedItems();
        $this->assertNull($this->item('B-02-002')->bcbaApproval(), 'the v3 note names no signed record or text hash');

        $this->authorizeStep('bcba-approvals-v1', 1);
        $this->artisan('pilot:import', ['--batch' => 'bcba-approvals-v1', '--step' => 1, '--by' => 'romulo@example.com'])->assertSuccessful();
        $this->assertSame(9, BcbaApproval::count());

        $d05 = $this->item('D-05-001')->bcbaApproval();
        $this->assertSame([true, 'Americo Silva, MS, BCBA, IBA', 'Rômulo Oliveira', 'Flow_ExamPrep_DomainD_D02_D04_D05_Approve_and_Lock_FILLABLE.pdf', '2026-12-11'],
            [$d05['explicit'], $d05['decided_by'], $d05['recorded_by'], $d05['record'], $d05['signed_on']]);
        $this->assertSame('approve', $this->item('B-02-002')->reviewState()['bcba']);

        $this->actingAs($admin)->get(route('staff.items.show', 'D-01-001'))->assertOk()
            ->assertSee('decided by Americo Silva, MS, BCBA, IBA; recorded by Rômulo Oliveira', false);

        // Re-run: nothing new. A record is never changed.
        $this->authorizeStep('bcba-approvals-v1', 1);
        $this->artisan('pilot:import', ['--batch' => 'bcba-approvals-v1', '--step' => 1, '--by' => 'romulo@example.com'])->assertSuccessful();
        $this->assertSame(9, BcbaApproval::count());
        $this->expectException(\Throwable::class);
        BcbaApproval::first()->update(['decided_by' => 'Someone Else']);
    }

    public function test_a_text_that_is_not_the_approved_one_is_refused(): void
    {
        $admin = $this->seedItems();
        $file = $this->pilotStep(1, 'bcba-approvals-v1')['bcba_approvals'];
        $file['approvals'][0]['text_sha256'] = str_repeat('0', 64);

        try {
            app(BcbaApprovals::class)->record($file, recorder: $admin);
            $this->fail('Expected a rejection.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('D-01-001', $e->errors());
        }
        $this->assertSame(0, BcbaApproval::count());
    }

    public function test_an_approval_covers_the_text_not_the_source_fields(): void
    {
        $admin = $this->seedItems();
        app(BcbaApprovals::class)->record($this->pilotStep(1, 'bcba-approvals-v1')['bcba_approvals'], recorder: $admin);

        Item::where('code', 'D-05-001')->update(['source_ref' => 'something else']);
        $this->assertTrue($this->item('D-05-001')->bcbaApproval()['explicit']);

        $en = $this->item('D-05-001')->translations->firstWhere('locale', 'en-US');
        $en->update(['rationale' => $en->rationale.' Changed.']);
        $this->assertFalse($this->item('D-05-001')->bcbaApproval()['explicit'] ?? false, 'a changed text is not covered');
    }

    public function test_domain_f_approvals_from_the_four_signed_records(): void
    {
        $this->seedBank();
        User::factory()->role(StaffRole::Admin)->create(['name' => 'Rômulo Oliveira', 'email' => 'romulo@example.com']);

        $this->authorizeStep('bcba-approvals-v1', 2);
        $this->artisan('pilot:import', ['--batch' => 'bcba-approvals-v1', '--step' => 2, '--by' => 'romulo@example.com'])->assertSuccessful();

        $this->assertSame(15, BcbaApproval::count());
        $this->assertSame(2, BcbaApproval::whereHas('item', fn ($q) => $q->where('code', 'F-10-001'))->count());
        $f02 = $this->item('F-02-001')->bcbaApproval();
        $this->assertSame([true, 'v4', 'Flow_ExamPrep_DomainF_Rationale_and_Source_Signoff_v2_SIGNED.pdf', 'Americo Silva, MS, BCBA, IBA'],
            [$f02['explicit'], $f02['label'], $f02['record'], $f02['decided_by']]);
        $this->assertSame('Flow_ExamPrep_DomainF_Signoff_v2_Addendum1_F-08-003_v3.pdf', $this->item('F-08-003')->bcbaApproval()['record']);
        $this->assertSame('Flow_ExamPrep_BCBA_Review_Record_2026-10-29__SIGNED.pdf and Flow_ExamPrep_Option_Length_Proposals_4_Items__SIGNED.pdf', $this->item('F-10-001')->bcbaApproval()['record']);
    }

    public function test_without_the_written_authorization_of_the_dry_run_nothing_is_recorded(): void
    {
        $this->seedBank();
        User::factory()->role(StaffRole::Admin)->create(['name' => 'Rômulo Oliveira', 'email' => 'romulo@example.com']);

        $this->artisan('pilot:import', ['--batch' => 'bcba-approvals-v1', '--step' => 2, '--dry-run' => true, '--by' => 'romulo@example.com'])
            ->expectsOutputToContain('Dry run: nothing was written.')->expectsOutputToContain('The real run needs the written authorization')->assertSuccessful();
        $this->artisan('pilot:import', ['--batch' => 'bcba-approvals-v1', '--step' => 2, '--by' => 'romulo@example.com'])
            ->expectsOutputToContain('Not written')->assertFailed();
        $this->assertSame(0, BcbaApproval::count());

        // An authorization without a person's name does not count.
        $this->authorizeStep('bcba-approvals-v1', 2, ['authorized_by' => 'Admin', 'authorized_on' => '2026-12-23', 'reference' => 'x']);
        $this->artisan('pilot:import', ['--batch' => 'bcba-approvals-v1', '--step' => 2, '--by' => 'romulo@example.com'])->assertFailed();
        $this->assertSame(0, BcbaApproval::count());

        $this->authorizeStep('bcba-approvals-v1', 2);
        $this->artisan('pilot:import', ['--batch' => 'bcba-approvals-v1', '--step' => 2, '--by' => 'romulo@example.com'])->assertSuccessful();
        $this->assertSame(15, BcbaApproval::count());
        $this->assertStringContainsString('real run authorized by Americo Silva, MS, BCBA, IBA, 2026-12-23', BcbaApproval::first()->recorded_from);
    }
}
