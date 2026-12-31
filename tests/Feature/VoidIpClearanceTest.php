<?php

namespace Tests\Feature;

use App\Enums\ItemStatus;
use App\Enums\StaffRole;
use App\Models\IpClearance;
use App\Models\Item;
use App\Models\PracticeSession;
use App\Models\User;
use App\Services\ItemWorkflow;
use Illuminate\Auth\Access\AuthorizationException;
use Tests\TestCase;

/** A test IP clearance on a real item (C-01-001, "test. is ok") is voided, kept in history, and the item is pending again. */
class VoidIpClearanceTest extends TestCase
{
    private User $admin;

    private function seedWithTestEntry(): Item
    {
        $this->seedBank();
        $this->admin = User::factory()->role(StaffRole::Admin)->create(['name' => 'Americo Silva', 'email' => 'admin@example.com']);
        $item = Item::where('code', 'C-01-001')->first();
        app(ItemWorkflow::class)->recordIpClearance($item, $this->admin, 'cleared', 'test. is ok');

        return $item->fresh();
    }

    public function test_command_voids_the_entry_keeps_it_and_the_item_is_pending_again(): void
    {
        $item = $this->seedWithTestEntry();
        $this->assertSame('cleared', $item->ip_clearance);

        $this->artisan('items:ip-clearance-void', ['code' => 'C-01-001', '--by' => 'admin@example.com', '--reason' => 'Test on a real item; not an authorized IP decision.', '--dry-run' => true])
            ->expectsOutputToContain('Dry run')->assertSuccessful();
        $this->assertSame('cleared', $item->fresh()->ip_clearance);

        $this->artisan('items:ip-clearance-void', ['code' => 'C-01-001', '--by' => 'admin@example.com', '--reason' => 'Test on a real item; not an authorized IP decision.'])
            ->expectsOutputToContain('C-01-001 IP clearance now: pending.')->assertSuccessful();

        $item = Item::where('code', 'C-01-001')->with('ipClearances')->first();
        $entry = $item->ipClearances->sole();
        $this->assertSame(['cleared', 'test. is ok', 'Americo Silva'], [$entry->decision, $entry->reference, $entry->decided_by_name], 'the entry is kept as it was');
        $this->assertTrue($entry->isVoid());
        $this->assertSame(['Americo Silva', 'Test on a real item; not an authorized IP decision.'], [$entry->voided_by_name, $entry->void_reason]);
        $this->assertSame('pending', $item->ip_clearance);
        $this->assertNull($item->currentIpClearance());
        $this->assertSame(0, IpClearance::where('decision', 'not_cleared')->count(), 'voiding is not a not-cleared decision');
        $this->assertSame('pending', $item->reviewState()['ip']);

        $this->artisan('items:ip-clearance-void', ['code' => 'C-01-001', '--by' => 'admin@example.com', '--reason' => 'again'])->assertFailed();
    }

    public function test_a_void_entry_never_unlocks_release(): void
    {
        $item = $this->seedWithTestEntry();
        $item->update(['status' => ItemStatus::Approved]);
        config(['examprep.release_gate_open' => true]);
        app(ItemWorkflow::class)->voidIpClearance($item->ipClearances()->sole(), $this->admin, 'Test entry.');

        $this->assertContains('IP clearance is not recorded as cleared on the current master.', $item->fresh()->releaseBlockers());
    }

    public function test_only_an_admin_voids_with_a_reason_and_the_staff_page_shows_it(): void
    {
        $item = $this->seedWithTestEntry();
        $entry = $item->ipClearances()->sole();

        try {
            app(ItemWorkflow::class)->voidIpClearance($entry, User::factory()->role(StaffRole::FairnessReviewer)->create(), 'x');
            $this->fail('Only admin voids.');
        } catch (AuthorizationException) {
        }
        $this->actingAs($this->admin)->post(route('staff.items.ip-clearance.void', [$item, $entry->id]), ['reason' => ''])->assertSessionHasErrors('reason');

        $this->actingAs($this->admin)->post(route('staff.items.ip-clearance.void', [$item, $entry->id]), ['reason' => 'Test on a real item.'])
            ->assertRedirect(route('staff.items.show', $item));
        $this->actingAs($this->admin)->get(route('staff.items.show', $item))
            ->assertSee('VOID')->assertSee('Not a decision.')->assertSee('test. is ok')
            ->assertSee('Pending: no decision on master version 1');
    }

    public function test_the_staff_footer_shows_pending_after_voiding(): void
    {
        $item = $this->seedWithTestEntry();
        app(ItemWorkflow::class)->voidIpClearance($item->ipClearances()->sole(), $this->admin, 'Test entry.');
        Item::whereIn('code', ['C-01', 'C-02'])->update(['status' => 'retired']);

        $this->learner();
        $this->actingAs(User::factory()->role(StaffRole::Tester)->create());
        $this->post(route('practice.domain', 'C'));
        $this->get(route('practice.question', [PracticeSession::sole(), 1]))->assertSee('IP clearance: pending.');
    }
}
