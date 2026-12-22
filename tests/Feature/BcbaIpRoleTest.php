<?php

namespace Tests\Feature;

use App\Enums\ItemStatus;
use App\Enums\StaffRole;
use App\Models\IpClearance;
use App\Models\Item;
use App\Models\User;
use App\Services\IpReviewExport;
use App\Services\ItemWorkflow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** One person's account with BCBA review and IP clearance, and nothing else. */
class BcbaIpRoleTest extends TestCase
{
    private function americo(): User
    {
        return User::factory()->role(StaffRole::BcbaIpReviewer)->create(['name' => 'Americo Silva', 'email' => 'a.silva@example.com']);
    }

    public function test_the_role_carries_bcba_and_ip_and_nothing_else(): void
    {
        $u = $this->americo();

        $this->assertTrue($u->hasRole('bcba_reviewer'));
        $this->assertTrue($u->hasRole(StaffRole::IP_CLEARANCE));
        $this->assertTrue($u->hasRole(null));
        foreach (['admin', 'fairness_reviewer', 'language_reviewer', 'tester', 'viewer'] as $other) {
            $this->assertFalse($u->hasRole($other), $other);
        }

        $admin = User::factory()->role(StaffRole::Admin)->create(['name' => 'Rômulo Oliveira']);
        $this->assertTrue($admin->hasRole(StaffRole::IP_CLEARANCE));
        foreach ([StaffRole::BcbaReviewer, StaffRole::FairnessReviewer, StaffRole::LanguageReviewer, StaffRole::Tester, StaffRole::Viewer] as $role) {
            $this->assertFalse(User::factory()->role($role)->create()->hasRole(StaffRole::IP_CLEARANCE), $role->value);
        }
    }

    public function test_it_takes_the_bcba_step_but_not_the_fairness_step(): void
    {
        $this->seedBank();
        $u = $this->americo();
        $workflow = app(ItemWorkflow::class);
        $item = Item::where('code', 'A-01-001')->first();
        $item->update(['status' => ItemStatus::BcbaReview]);

        $item = $workflow->advance($item->fresh(), $u);
        $this->assertSame(ItemStatus::FairnessReview, $item->status);

        $this->expectException(AuthorizationException::class);
        $workflow->advance($item->fresh(), $u);
    }

    public function test_it_records_notes_and_voids_ip_entries_under_its_own_name(): void
    {
        $this->seedBank();
        $u = $this->americo();
        $workflow = app(ItemWorkflow::class);
        $item = Item::where('code', 'A-01-001')->first();

        $entry = $workflow->recordIpClearance($item, $u, 'cleared', 'IP form signed by Americo Silva, 2026-12-22, line A-01-001');
        $this->assertSame(['Americo Silva', $u->id], [$entry->decided_by_name, $entry->recorded_by]);
        $this->assertSame('cleared', $item->fresh()->ip_clearance);

        $this->assertSame(1, $workflow->noteIpClearances([$entry], $u, 'Checked against the signed form.'));
        $workflow->voidIpClearance($entry->fresh(), $u, 'Entered on the wrong item.');
        $this->assertSame('pending', $item->fresh()->ip_clearance);
        $this->assertSame('Americo Silva', IpClearance::find($entry->id)->voided_by_name);

        $this->artisan('items:ip-clearance', ['codes' => ['A-01-001'], '--by' => 'a.silva@example.com', '--reference' => 'IP form, line A-01-001'])
            ->assertSuccessful();
        $this->assertSame('cleared', $item->fresh()->ip_clearance);
    }

    public function test_it_cannot_do_admin_work(): void
    {
        $this->seedBank();
        $u = $this->americo();
        $item = Item::where('code', 'A-01-001')->first();

        try {
            app(ItemWorkflow::class)->retire($item, $u, 'No.');
            $this->fail('bcba_ip_reviewer must not retire items.');
        } catch (AuthorizationException) {
        }

        try {
            app(IpReviewExport::class)->build(['A'], $u);
            $this->fail('bcba_ip_reviewer must not export.');
        } catch (ValidationException) {
        }

        $this->actingAs($u)->get(route('staff.exports.ip-review', ['domains' => 'A']))->assertForbidden();
        $this->assertSame(ItemStatus::Draft, $item->fresh()->status);
    }

    public function test_the_item_page_shows_it_the_ip_form(): void
    {
        $this->seedBank();
        $u = $this->americo();

        $this->actingAs($u)->get(route('staff.items.show', 'A-01-001'))
            ->assertOk()
            ->assertSee(route('staff.items.ip-clearance', 'A-01-001'), false);

        $this->actingAs(User::factory()->role(StaffRole::BcbaReviewer)->create(['name' => 'Ana Costa']))
            ->get(route('staff.items.show', 'A-01-001'))
            ->assertOk()
            ->assertDontSee(route('staff.items.ip-clearance', 'A-01-001'), false);
    }

    public function test_staff_create_accepts_the_role(): void
    {
        $this->artisan('staff:create', ['email' => 'a.silva@example.com', '--name' => 'Americo Silva', '--role' => 'bcba_ip_reviewer', '--generate-password' => true])
            ->expectsOutputToContain('Staff account ready: a.silva@example.com (bcba_ip_reviewer)')
            ->assertSuccessful();

        $this->assertSame(StaffRole::BcbaIpReviewer, User::where('email', 'a.silva@example.com')->first()->role);
    }
}
