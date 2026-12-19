<?php

namespace Tests\Feature;

use App\Enums\ItemStatus;
use App\Enums\StaffRole;
use App\Models\IpClearance;
use App\Models\Item;
use App\Models\User;
use App\Services\ItemWorkflow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** IP clearance: admin only, tied to the current master, required for release. */
class IpClearanceTest extends TestCase
{
    private const CODES_32 = [
        'F-01-001', 'F-02-001', 'F-03-001', 'F-04-001', 'F-05-001-R', 'F-05-002', 'F-06-001-R', 'F-06-002', 'F-07-001', 'F-08-001-R',
        'F-08-002', 'F-08-003', 'F-09-001', 'F-10-001', 'A-01-001', 'A-02-001', 'A-03-001', 'A-04-001', 'A-05-001', 'A-01-002',
        'A-02-002', 'A-06-001', 'A-07-001', 'A-08-001', 'B-01-001', 'B-01-002', 'B-01-003', 'B-02-001', 'B-02-002', 'B-03-001',
        'B-03-002', 'B-03-003',
    ];

    private function admin(): User
    {
        return User::factory()->role(StaffRole::Admin)->create(['name' => 'Americo Silva', 'email' => 'admin@example.com']);
    }

    public function test_the_32_items_start_pending_and_the_import_never_clears_them(): void
    {
        $this->seedBank();

        $this->assertSame(['pending'], Item::whereIn('code', self::CODES_32)->pluck('ip_clearance')->unique()->values()->all());
        $this->assertSame(0, IpClearance::count());
    }

    public function test_only_an_admin_records_it_and_a_reference_is_required(): void
    {
        $this->seedBank();
        $item = Item::where('code', 'A-01-001')->first();
        $workflow = app(ItemWorkflow::class);

        foreach ([StaffRole::BcbaReviewer, StaffRole::FairnessReviewer, StaffRole::LanguageReviewer, StaffRole::Tester, StaffRole::Viewer] as $role) {
            try {
                $workflow->recordIpClearance($item, User::factory()->role($role)->create(), 'cleared', 'Memo');
                $this->fail("{$role->value} must not record IP clearance.");
            } catch (AuthorizationException) {
            }
        }

        $this->expectException(ValidationException::class);
        $workflow->recordIpClearance($item, $this->admin(), 'cleared', ' ');
    }

    public function test_command_records_the_decision_on_the_current_master_without_changing_status(): void
    {
        $this->seedBank();
        $this->admin();

        $this->artisan('items:ip-clearance', ['codes' => self::CODES_32, '--by' => 'admin@example.com', '--reference' => 'IP review 2026-12', '--dry-run' => true])
            ->expectsOutputToContain('Dry run')->assertSuccessful();
        $this->assertSame(0, IpClearance::count());

        $this->artisan('items:ip-clearance', ['codes' => self::CODES_32, '--by' => 'admin@example.com', '--reference' => 'IP review 2026-12'])
            ->expectsOutputToContain('32 item(s): IP clearance cleared')->assertSuccessful();

        foreach (Item::whereIn('code', self::CODES_32)->with('ipClearances')->get() as $item) {
            $c = $item->currentIpClearance();
            $this->assertSame(['cleared', 'cleared', $item->master_version, $item->version], [$item->ip_clearance, $c->decision, $c->master_version, $c->item_version], $item->code);
            $this->assertSame(ItemStatus::Draft, $item->status);
        }

        $this->artisan('items:ip-clearance', ['codes' => ['A-01-001', 'Z-99'], '--by' => 'admin@example.com', '--reference' => 'x'])->assertFailed();
        $this->artisan('items:ip-clearance', ['codes' => ['A-01-001'], '--by' => 'admin@example.com'])->assertFailed();
    }

    public function test_a_changed_master_goes_back_to_pending_and_only_that_item(): void
    {
        $this->seedBank();
        $admin = $this->admin();
        foreach (Item::whereIn('code', ['A-05-001', 'A-04-001'])->get() as $item) {
            app(ItemWorkflow::class)->recordIpClearance($item, $admin, 'cleared', 'IP review 2026-12');
        }

        $file = $this->pilotStep(2, 'domain-a');
        $file['masters'] = array_values(array_filter($file['masters'], fn ($m) => $m['item_code'] === 'A-05-001'));
        $file['masters'][0]['stem'] .= ' (revised)';
        $file['masters'][0]['master_version'] = 2;
        $file['step'] = 4;
        $this->importFile($file);

        $changed = Item::where('code', 'A-05-001')->with('ipClearances')->first();
        $this->assertSame('pending', $changed->ip_clearance);
        $this->assertNull($changed->currentIpClearance());
        $this->assertSame(1, $changed->ipClearances->sole()->master_version, 'the old decision stays as history');
        $this->assertSame('cleared', Item::where('code', 'A-04-001')->with('ipClearances')->first()->currentIpClearance()->decision);
    }

    public function test_release_needs_ip_clearance_and_fairness_on_the_current_master(): void
    {
        $this->seedBank();
        $admin = $this->admin();
        config(['examprep.release_gate_open' => true]);
        $workflow = app(ItemWorkflow::class);

        // A Domain A item with fairness approved: blocked only by IP clearance.
        $item = Item::where('code', 'A-02-001')->first();
        $item->update(['status' => ItemStatus::Approved]);
        $this->assertSame(['IP clearance is not recorded as cleared on the current master.'], $item->fresh()->releaseBlockers());
        try {
            $workflow->advance($item->fresh(), $admin);
            $this->fail('Release must wait for IP clearance.');
        } catch (ValidationException) {
        }
        $workflow->recordIpClearance($item->fresh(), $admin, 'not_cleared', 'IP review 2026-12', 'Stem too close to a published item.');
        $this->assertNotEmpty($item->fresh()->releaseBlockers(), 'not_cleared does not unlock release');
        $workflow->recordIpClearance($item->fresh(), $admin, 'cleared', 'IP review 2026-12, after revision');
        $workflow->advance($item->fresh(), $admin);
        $this->assertSame(ItemStatus::Released, $item->fresh()->status);

        // A prototype-era item with no fairness decision: IP alone is not enough.
        $other = Item::where('code', 'C-02')->first();
        $other->update(['status' => ItemStatus::Approved]);
        $workflow->recordIpClearance($other->fresh(), $admin, 'cleared', 'IP review 2026-12');
        $this->assertSame(['No fairness approval on the current master.'], $other->fresh()->releaseBlockers());
    }

    public function test_staff_page_and_evidence(): void
    {
        $this->seedBank();
        $admin = $this->admin();
        $item = Item::where('code', 'B-03-002')->first();

        $this->actingAs($admin)->get(route('staff.items.show', $item))->assertSee('Pending: no decision on master version 1')->assertSee('Record IP cleared');
        $this->actingAs(User::factory()->role(StaffRole::Viewer)->create())->get(route('staff.items.show', $item))->assertDontSee('Record IP cleared');

        app(ItemWorkflow::class)->recordIpClearance($item, $admin, 'cleared', 'IP review 2026-12');
        $this->actingAs($admin)->get(route('staff.items.show', $item))->assertSee('Current master (master version 1, revision 1): cleared')->assertSee('Reference: IP review 2026-12');
        $this->artisan('pilot:evidence', ['--domain' => 'B'])->expectsOutputToContain('IP clearance on current master')->assertSuccessful();
    }

    public function test_nothing_is_recorded_before_the_ip_clearance_authorization_is_signed(): void
    {
        $this->seedBank();
        config(['examprep.ip_authorization_signed' => false]);
        $admin = $this->admin();
        $item = Item::where('code', 'B-03-002')->first();

        $this->actingAs($admin)->get(route('staff.items.show', $item))->assertSee('Not open yet.')->assertDontSee('Record IP cleared');
        try {
            app(ItemWorkflow::class)->recordIpClearance($item, $admin, 'cleared', 'IP review 2026-12');
            $this->fail('Expected a rejection.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('authorization', $e->errors());
        }
        $this->assertSame(0, \App\Models\IpClearance::count());
    }

    public function test_decisions_are_recorded_under_a_persons_name_not_a_generic_account(): void
    {
        $this->seedBank();
        $item = Item::where('code', 'B-03-002')->first();
        $generic = User::factory()->role(StaffRole::Admin)->create(['name' => 'Admin', 'email' => 'ops@example.com']);

        $this->actingAs($generic)->get(route('staff.items.show', $item))->assertSee('does not identify a person')->assertDontSee('Record IP cleared');
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        try {
            app(ItemWorkflow::class)->recordIpClearance($item, $generic, 'cleared', 'IP review 2026-12');
        } finally {
            $this->assertSame(0, \App\Models\IpClearance::count());
            $this->artisan('staff:name', ['email' => 'ops@example.com', 'name' => 'Admin'])->assertFailed();
            $this->artisan('staff:name', ['email' => 'ops@example.com', 'name' => 'Americo Silva'])->assertSuccessful();
            $entry = app(ItemWorkflow::class)->recordIpClearance($item->fresh(), $generic->fresh(), 'cleared', 'IP review 2026-12');
            $this->assertSame('Americo Silva', $entry->decided_by_name);
        }
    }

    public function test_ip_history_lists_every_entry_and_the_missing_numbers(): void
    {
        $this->seedBank();
        $admin = $this->admin();
        $workflow = app(ItemWorkflow::class);
        $first = $workflow->recordIpClearance(Item::where('code', 'B-03-002')->first(), $admin, 'not_cleared', 'Test entry');
        $kept = $workflow->recordIpClearance(Item::where('code', 'C-01-001')->first(), $admin, 'cleared', 'IP review 2026-12');
        $first->delete();

        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('items:ip-history'));
        $output = \Illuminate\Support\Facades\Artisan::output();
        $this->assertStringContainsString('C-01-001', $output);

        // Numbers used by rolled-back inserts (other tests, on PostgreSQL) may be listed
        // too, so check the list holds the deleted entry and not the kept one.
        $this->assertSame(1, preg_match('/Numbers not in the table: ([\d, ]+) \(/', $output, $m), $output);
        $missing = array_map('intval', explode(', ', $m[1]));
        $this->assertContains($first->id, $missing);
        $this->assertNotContains($kept->id, $missing);

        $this->actingAs($admin)->get(route('staff.items.show', 'C-01-001'))->assertSee('(entry numbers are shared by all items)');
    }
}
