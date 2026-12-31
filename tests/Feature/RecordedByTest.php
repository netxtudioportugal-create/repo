<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\DecisionCarryOver;
use App\Models\IpClearance;
use App\Models\Item;
use App\Models\RecorderNote;
use App\Models\User;
use App\Services\ItemWorkflow;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\TestCase;

/** Who decided and who entered it are kept apart (IP Clearance Authorization v5); older records get a recorder note, never a rewrite. */
class RecordedByTest extends TestCase
{
    private User $romulo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBank();
        $this->romulo = User::factory()->role(StaffRole::Admin)->create(['name' => 'Rômulo Oliveira', 'email' => 'romulo@example.com']);
    }

    public function test_a_new_ip_entry_keeps_who_decided_and_who_entered_it(): void
    {
        $item = Item::where('code', 'B-03-002')->first();
        $entry = app(ItemWorkflow::class)->recordIpClearance($item, $this->romulo, 'cleared', 'IP_Clearance_SIGNED.pdf', null, 'Americo Silva');

        $this->assertSame(['Americo Silva', 'Rômulo Oliveira', $this->romulo->id], [$entry->decided_by_name, $entry->recorded_by_name, $entry->recorded_by]);
        $this->assertNull($entry->decided_by, 'Americo Silva has no staff account here');
        $this->assertSame('Rômulo Oliveira (authorized by Americo Silva)', $entry->load('recorderNotes')->recordedByText());

        $this->actingAs($this->romulo)->get(route('staff.items.show', $item))
            ->assertSee('decided by Americo Silva')->assertSee('Recorded by Rômulo Oliveira (authorized by Americo Silva)');
        $this->assertSame(0, Artisan::call('items:ip-history'));
        $this->assertStringContainsString('Rômulo Oliveira (authorized by Americo Silva)', Artisan::output());

        $own = app(ItemWorkflow::class)->recordIpClearance(Item::where('code', 'C-01-001')->first(), $this->romulo, 'cleared', 'IP review 2026-12');
        $this->assertSame('Rômulo Oliveira', $own->load('recorderNotes')->recordedByText(), 'deciding and entering it oneself');

        $this->expectException(ValidationException::class);
        app(ItemWorkflow::class)->recordIpClearance($item->fresh(), $this->romulo, 'cleared', 'x', null, 'Admin');
    }

    public function test_the_form_and_the_command_take_who_decided(): void
    {
        $item = Item::where('code', 'B-03-002')->first();
        $this->actingAs($this->romulo)->get(route('staff.items.show', $item))->assertSee('name="decided_by"', false);
        $this->actingAs($this->romulo)->post(route('staff.items.ip-clearance', $item), ['decision' => 'cleared', 'reference' => 'IP_Clearance_SIGNED.pdf', 'decided_by' => 'Americo Silva', 'version' => $item->version])
            ->assertRedirect(route('staff.items.show', $item));
        $this->assertSame(['Americo Silva', 'Rômulo Oliveira'], [IpClearance::sole()->decided_by_name, IpClearance::sole()->recorded_by_name]);

        $this->artisan('items:ip-clearance', ['codes' => ['C-01-001'], '--by' => 'romulo@example.com', '--decided-by' => 'Americo Silva', '--reference' => 'IP_Clearance_SIGNED.pdf'])
            ->expectsOutputToContain('decided by Americo Silva, recorded by Rômulo Oliveira')->assertSuccessful();
    }

    public function test_older_records_get_a_recorder_note_and_are_not_changed(): void
    {
        $item = Item::where('code', 'B-03-002')->first();
        $generic = User::factory()->role(StaffRole::Admin)->create(['name' => 'Admin', 'email' => 'ops@example.com']);
        $entry = IpClearance::create([
            'item_id' => $item->id, 'master_version' => $item->master_version, 'item_version' => $item->version, 'content_hash' => $item->content_hash,
            'decision' => 'cleared', 'reference' => 'test', 'decided_by' => $generic->id, 'decided_by_name' => 'Admin',
        ]);
        $americoAccount = User::factory()->role(StaffRole::Admin)->create(['name' => 'Americo Silva', 'email' => 'shared@example.com']);
        $note = $entry->notes()->create(['note' => 'Developer test entries.', 'written_by' => $americoAccount->id, 'written_by_name' => 'Americo Silva']);
        $carry = DecisionCarryOver::create([
            'item_id' => $item->id, 'kind' => 'fairness', 'source_id' => 1,
            'from_master_version' => 1, 'from_item_version' => 1, 'from_content_hash' => str_repeat('a', 64),
            'to_master_version' => 2, 'to_item_version' => 2, 'to_content_hash' => str_repeat('b', 64),
            'text_sha256' => str_repeat('c', 64), 'basis' => 'kept with unchanged text', 'decided_by' => 'Americo Silva', 'decided_on' => '2026-12-17',
        ]);
        $this->assertSame('not kept: entered before decided by and recorded by were kept apart, under the account name "Admin"', $entry->load('recorderNotes')->recordedByText());

        $common = ['--recorded-by' => 'Rômulo Oliveira', '--authorized-by' => 'Americo Silva', '--by' => 'romulo@example.com'];
        $this->artisan('records:recorded-by', ['kind' => 'ip-entry', 'refs' => [(string) $entry->id], '--dry-run' => true] + $common)->expectsOutputToContain('Dry run')->assertSuccessful();
        $this->assertSame(0, RecorderNote::count());

        $this->artisan('records:recorded-by', ['kind' => 'ip-entry', 'refs' => [(string) $entry->id]] + $common)->expectsOutputToContain('Recorder note added to 1 record(s).')->assertSuccessful();
        $this->artisan('records:recorded-by', ['kind' => 'ip-note', 'refs' => [(string) $note->id]] + $common)->assertSuccessful();
        $this->artisan('records:recorded-by', ['kind' => 'carry-over', 'refs' => [(string) $carry->id]] + $common)->expectsOutputToContain('Recorder note added to 1 record(s).')->assertSuccessful();
        $this->artisan('records:recorded-by', ['kind' => 'ip-entry', 'refs' => [(string) $entry->id]] + $common)->expectsOutputToContain('1 already had it')->assertSuccessful();
        $this->assertSame(3, RecorderNote::count());

        $fresh = IpClearance::with('recorderNotes')->find($entry->id);
        $this->assertSame(['Admin', null, 'test'], [$fresh->decided_by_name, $fresh->recorded_by_name, $fresh->reference], 'the entry is not changed');
        $this->assertStringStartsWith('Rômulo Oliveira (authorized by Americo Silva), per note by Rômulo Oliveira', $fresh->recordedByText());
        $this->assertSame('Americo Silva', $note->fresh()->written_by_name, 'the note is not changed');
        $this->assertNull($carry->fresh()->recorded_by_name, 'the carry-over is not changed');
        $this->assertStringStartsWith('Rômulo Oliveira (authorized by Americo Silva)', $carry->load('recorderNotes')->recordedByFromNotes());

        $this->assertSame(0, Artisan::call('items:ip-history'));
        $output = Artisan::output();
        $this->assertStringContainsString('entered by Rômulo Oliveira (authorized by Americo Silva)', $output);
        $this->actingAs($this->romulo)->get(route('staff.items.show', $item))->assertSee('Recorded by Rômulo Oliveira (authorized by Americo Silva), per note by');
    }

    public function test_a_recorder_note_needs_named_people_and_is_final(): void
    {
        $item = Item::where('code', 'B-03-002')->first();
        $entry = app(ItemWorkflow::class)->recordIpClearance($item, $this->romulo, 'cleared', 'x');

        foreach ([['Admin', null], ['Rômulo Oliveira', 'admin@example.com']] as [$recordedBy, $authorizedBy]) {
            try {
                app(ItemWorkflow::class)->addRecorderNotes([$entry], $this->romulo, $recordedBy, $authorizedBy);
                $this->fail('A name that does not identify a person is refused.');
            } catch (ValidationException) {
            }
        }
        $this->assertSame(0, RecorderNote::count());

        app(ItemWorkflow::class)->addRecorderNotes([$entry], $this->romulo, 'Rômulo Oliveira', 'Americo Silva');
        $note = RecorderNote::sole();
        $row = fn () => DB::table('recorder_notes')->where('id', $note->id);
        $this->assertRefused(fn () => $row()->update(['recorded_by_name' => 'Someone Else']));
        $this->assertRefused(fn () => $row()->update(['authorized_by_name' => null]));
        $this->assertRefused(fn () => $row()->delete());
        $this->assertSame('Rômulo Oliveira', $row()->value('recorded_by_name'));

        $this->expectException(LogicException::class);
        $note->delete();
    }

    public function test_staff_list_shows_email_display_name_and_role(): void
    {
        User::factory()->role(StaffRole::Admin)->create(['name' => 'Admin', 'email' => 'ops@example.com']);

        // One table row holds both the e-mail and the name, and expectsOutputToContain
        // counts only one expectation per written line, so read the whole output.
        $this->assertSame(0, Artisan::call('staff:list'));
        $output = Artisan::output();
        foreach (['romulo@example.com', 'Rômulo Oliveira', 'no: decisions and entries are refused', 'Read only'] as $text) {
            $this->assertStringContainsString($text, $output);
        }
    }

    /** The statement must fail; a savepoint keeps the test's transaction usable on Postgres. */
    private function assertRefused(\Closure $statement): void
    {
        try {
            DB::transaction($statement);
        } catch (QueryException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('The database accepted the change.');
    }
}
