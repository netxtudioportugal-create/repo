<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\IpClearance;
use App\Models\Item;
use App\Models\ItemStatusChange;
use App\Models\User;
use App\Services\ItemWorkflow;
use App\Support\AuditTime;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

/** Record times are stored in UTC, set by the server, final once saved, and shown in New York time plus the viewer's zone. */
class RecordTimesTest extends TestCase
{
    public function test_the_app_stores_in_utc_whatever_the_environment_says(): void
    {
        $this->assertSame('UTC', config('app.timezone'));
        $this->assertSame('UTC', date_default_timezone_get());
        $this->assertSame('UTC', config('database.connections.pgsql.timezone'));
    }

    public function test_staff_times_show_new_york_time_and_the_viewers_own_zone(): void
    {
        $winter = Carbon::parse('2026-12-11 02:15:00', 'UTC');
        $this->assertSame('2026-12-10 21:15 EST · 01:15 CVT (Dec 11)', AuditTime::show($winter, 'Atlantic/Cape_Verde'));
        $this->assertSame('2026-12-10 21:15 EST', AuditTime::show($winter, 'America/New_York'));
        $this->assertSame('2026-12-10 21:15 EST · 02:15 WET (Dec 11)', AuditTime::show($winter, 'Europe/Lisbon'));

        $summer = Carbon::parse('2026-07-01 12:00:00', 'UTC');
        $this->assertSame('2026-07-01 08:00 EDT · 11:00 CVT', AuditTime::show($summer, 'Atlantic/Cape_Verde'));

        $this->assertSame('', AuditTime::show(null));
        $this->assertSame('2026-12-11 02:15:00', $winter->format('Y-m-d H:i:s'), 'display never changes the stored time');
    }

    public function test_the_viewer_zone_comes_from_the_device_cookie_and_must_be_a_zone_name(): void
    {
        $this->travelTo(Carbon::parse('2026-12-12 17:00:00', 'UTC'));
        $this->seedBank();
        $admin = User::factory()->role(StaffRole::Admin)->create();
        $item = Item::where('code', 'C-01-001')->first();
        app(ItemWorkflow::class)->recordIpClearance($item, $admin, 'cleared', 'test reference');

        $this->actingAs($admin)->withUnencryptedCookie('tz', 'Atlantic/Cape_Verde')
            ->get(route('staff.items.show', $item))->assertSee('CVT');
        $this->actingAs($admin)->withUnencryptedCookie('tz', '+01:00')
            ->get(route('staff.items.show', $item))->assertDontSee('+01:00')->assertSee('EST');
    }

    public function test_a_record_time_passed_in_is_replaced_by_the_server_time(): void
    {
        $this->seedBank();
        $item = Item::first();
        $this->travelTo(Carbon::parse('2026-12-12 17:00:00', 'UTC'));

        $change = ItemStatusChange::forceCreate([
            'item_id' => $item->id, 'item_version' => $item->version, 'to_status' => 'draft',
            'created_at' => '2020-01-01 00:00:00',
        ]);

        $this->assertSame('2026-12-12 17:00:00', $change->fresh()->created_at->format('Y-m-d H:i:s'));
    }

    public function test_record_times_and_voids_cannot_be_edited_once_saved(): void
    {
        $this->seedBank();
        $admin = User::factory()->role(StaffRole::Admin)->create();
        $item = Item::where('code', 'C-01-001')->first();
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'UTC'));
        $entry = app(ItemWorkflow::class)->recordIpClearance($item, $admin, 'cleared', 'test reference');

        try {
            $entry->forceFill(['created_at' => '2026-12-01 00:00:00'])->save();
            $this->fail('created_at was changed');
        } catch (LogicException) {
        }

        $this->travelTo(Carbon::parse('2026-12-11 12:00:00', 'UTC'));
        app(ItemWorkflow::class)->voidIpClearance($entry->fresh(), $admin, 'Recorded in error.');
        $entry = IpClearance::find($entry->id);
        $this->assertSame('2026-12-11 12:00:00', $entry->voided_at->format('Y-m-d H:i:s'), 'the server sets the void time');
        $this->assertSame('2026-12-10 10:00:00', $entry->created_at->format('Y-m-d H:i:s'));

        $this->expectException(LogicException::class);
        $entry->forceFill(['voided_at' => '2026-12-12 00:00:00'])->save();
    }

    public function test_the_database_refuses_to_change_a_record_time_even_with_raw_sql(): void
    {
        $this->seedBank();
        $change = ItemStatusChange::orderBy('id')->firstOrFail();
        $was = DB::table('item_status_changes')->where('id', $change->id)->value('created_at');

        $this->assertRefused(fn () => DB::table('item_status_changes')->where('id', $change->id)->update(['created_at' => '2020-01-01 00:00:00']));
        $this->assertSame($was, DB::table('item_status_changes')->where('id', $change->id)->value('created_at'));

        DB::table('item_status_changes')->where('id', $change->id)->update(['note' => 'other fields still change']);
        $this->assertSame('other fields still change', $change->fresh()->note);
    }

    public function test_the_database_keeps_a_void_final_but_a_staff_account_can_still_be_removed(): void
    {
        $this->seedBank();
        $admin = User::factory()->role(StaffRole::Admin)->create(['name' => 'Americo Silva']);
        $item = Item::where('code', 'C-01-001')->first();
        $entry = app(ItemWorkflow::class)->recordIpClearance($item, $admin, 'cleared', 'test reference');
        app(ItemWorkflow::class)->voidIpClearance($entry->fresh(), $admin, 'Recorded in error.');
        $row = fn () => DB::table('ip_clearances')->where('id', $entry->id);

        foreach ([['voided_at', '2020-01-01 00:00:00'], ['voided_at', null], ['void_reason', 'changed later'], ['voided_by_name', 'Someone else']] as [$column, $value]) {
            $this->assertRefused(fn () => $row()->update([$column => $value]));
        }
        $this->assertSame('Recorded in error.', $row()->value('void_reason'));

        $admin->delete();
        $this->assertSame([null, null, 'Americo Silva', 'Americo Silva'], [$row()->value('decided_by'), $row()->value('voided_by'), $row()->value('decided_by_name'), $row()->value('voided_by_name')]);
    }

    /** The statement must fail; a savepoint keeps the test's transaction usable on Postgres. */
    private function assertRefused(\Closure $statement): void
    {
        try {
            DB::transaction($statement);
        } catch (QueryException $e) {
            $this->assertMatchesRegularExpression('/cannot be changed/', $e->getMessage());

            return;
        }
        $this->fail('The database accepted the change.');
    }

    public function test_the_void_time_is_not_mass_assignable(): void
    {
        $this->assertNotContains('voided_at', (new IpClearance)->getFillable());
    }

    public function test_time_check_is_a_read_only_dry_run(): void
    {
        $this->seedBank();
        $before = ItemStatusChange::count();

        $this->artisan('records:time-check')
            ->expectsOutputToContain('Dry run: nothing is changed.')
            ->expectsOutputToContain('No record time looks out of place.')
            ->assertSuccessful();

        $this->assertSame($before, ItemStatusChange::count());
    }
}
