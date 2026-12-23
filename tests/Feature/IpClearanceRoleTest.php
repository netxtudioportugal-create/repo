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

/** The ip_clearance role: IP entries only, under the same checks as admin. */
class IpClearanceRoleTest extends TestCase
{
    private function ipAccount(array $attributes = []): User
    {
        return User::factory()->role(StaffRole::IpClearance)->create($attributes + ['name' => 'Americo Silva', 'email' => 'ip@example.com']);
    }

    public function test_it_records_notes_and_voids_ip_entries(): void
    {
        $this->seedBank();
        $u = $this->ipAccount();
        $workflow = app(ItemWorkflow::class);
        $item = Item::where('code', 'A-01-001')->first();

        $entry = $workflow->recordIpClearance($item, $u, 'cleared', 'IP form signed by Americo Silva, 2026-12-22, line A-01-001');
        $this->assertSame(['Americo Silva', $u->id], [$entry->decided_by_name, $entry->recorded_by]);
        $this->assertSame(1, $workflow->noteIpClearances([$entry], $u, 'Checked against the signed form.'));
        $workflow->voidIpClearance($entry->fresh(), $u, 'Entered on the wrong item.');
        $this->assertSame('pending', $item->fresh()->ip_clearance);
        $this->assertSame('Americo Silva', IpClearance::find($entry->id)->voided_by_name);

        $this->artisan('items:ip-clearance', ['codes' => ['A-01-001'], '--by' => 'ip@example.com', '--reference' => 'IP form, line A-01-001'])
            ->assertSuccessful();
        $this->assertSame('cleared', $item->fresh()->ip_clearance);
    }

    public function test_the_same_checks_as_admin_apply(): void
    {
        $this->seedBank();
        $item = Item::where('code', 'A-01-001')->first();
        $workflow = app(ItemWorkflow::class);

        // A name that does not identify a person is refused, as for admin.
        try {
            $workflow->recordIpClearance($item, $this->ipAccount(['name' => 'IP Admin', 'email' => 'generic@example.com']), 'cleared', 'Memo');
            $this->fail('A generic name must be refused.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('name', $e->errors());
        }

        // Nothing is recorded before the IP Clearance Authorization is signed, as for admin.
        config(['examprep.ip_authorization_signed' => false]);
        try {
            $workflow->recordIpClearance($item, $this->ipAccount(), 'cleared', 'Memo');
            $this->fail('Must wait for the signed authorization.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('authorization', $e->errors());
        }

        $this->assertSame(0, IpClearance::count());
    }

    public function test_it_takes_no_review_step_and_no_admin_work(): void
    {
        $this->seedBank();
        $u = $this->ipAccount();
        $workflow = app(ItemWorkflow::class);
        $item = Item::where('code', 'A-01-001')->first();

        $this->assertTrue($u->hasRole(StaffRole::IP_CLEARANCE));
        $this->assertFalse($u->hasRole(null));
        $this->assertFalse($u->takesReviewSteps());
        foreach (['admin', 'bcba_reviewer', 'fairness_reviewer', 'language_reviewer', 'tester'] as $other) {
            $this->assertFalse($u->hasRole($other), $other);
        }

        $refused = [
            'send to BCBA review' => fn () => $workflow->advance($item->fresh(), $u),
            'BCBA step' => function () use ($workflow, $item, $u) {
                $item->update(['status' => ItemStatus::BcbaReview]);
                $workflow->advance($item->fresh(), $u);
            },
            'send back to draft' => fn () => $workflow->returnToDraft($item->fresh(), $u, 'No.'),
            'retire' => fn () => $workflow->retire($item->fresh(), $u, 'No.'),
        ];
        foreach ($refused as $what => $action) {
            try {
                $action();
                $this->fail("ip_clearance must not: {$what}.");
            } catch (AuthorizationException) {
            }
        }
        $this->assertSame(ItemStatus::BcbaReview, $item->fresh()->status);

        $this->expectException(ValidationException::class);
        app(IpReviewExport::class)->build(['A'], $u);
    }

    public function test_the_item_page_shows_the_ip_form_and_no_review_buttons(): void
    {
        $this->seedBank();
        Item::where('code', 'A-01-001')->update(['status' => ItemStatus::BcbaReview->value]);

        $this->actingAs($this->ipAccount())->get(route('staff.items.show', 'A-01-001'))
            ->assertOk()
            ->assertSee(route('staff.items.ip-clearance', 'A-01-001'), false)
            ->assertDontSee('Send back to draft')
            ->assertDontSee('Approve content, send to fairness review');
    }

    public function test_staff_create_accepts_the_role(): void
    {
        $this->artisan('staff:create', ['email' => 'ip@example.com', '--name' => 'Americo Silva', '--role' => 'ip_clearance', '--generate-password' => true])
            ->expectsOutputToContain('Staff account ready: ip@example.com (ip_clearance)')
            ->assertSuccessful();
    }
}
