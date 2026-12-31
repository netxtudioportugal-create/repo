<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\IpClearance;
use App\Models\IpClearanceNote;
use App\Models\Item;
use App\Models\User;
use App\Services\ItemWorkflow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\TestCase;

/**
 * Developer test entries recorded and voided under the generic "Admin" account
 * get a correction note. The entries keep "Admin" and "invalidated" as they
 * were recorded; the note is added next to them and is final.
 */
class IpClearanceNoteTest extends TestCase
{
    private const NOTE = 'Developer test entries. Voided at the request of Americo Silva, Trello, 2026-12-10.';

    private User $writer;

    /** @return list<IpClearance> two void test entries, as on staging */
    private function seedVoidTestEntries(): array
    {
        $this->seedBank();
        $this->writer = User::factory()->role(StaffRole::Admin)->create(['name' => 'Romulo Oliveira', 'email' => 'writer@example.com']);
        $generic = User::factory()->role(StaffRole::Admin)->create(['name' => 'Admin', 'email' => 'ops@example.com']);

        return Item::whereIn('code', ['C-01-001', 'B-03-002'])->orderBy('code')->get()->map(function (Item $item) use ($generic) {
            $entry = IpClearance::create([
                'item_id' => $item->id, 'master_version' => $item->master_version, 'item_version' => $item->version,
                'content_hash' => $item->content_hash, 'decision' => 'cleared', 'reference' => 'test',
                'decided_by' => $generic->id, 'decided_by_name' => 'Admin',
            ]);
            $entry->voided_at = now();
            $entry->update(['voided_by' => $generic->id, 'voided_by_name' => 'Admin', 'void_reason' => 'invalidated']);

            return $entry->fresh();
        })->all();
    }

    public function test_the_command_adds_the_note_and_leaves_the_entries_as_recorded(): void
    {
        [$a, $b] = $this->seedVoidTestEntries();
        $range = "{$a->id}-{$b->id}";
        $args = ['entries' => [$range], '--by' => 'writer@example.com', '--note' => self::NOTE];

        $this->artisan('items:ip-clearance-note', $args + ['--dry-run' => true])->expectsOutputToContain('Dry run')->assertSuccessful();
        $this->assertSame(0, IpClearanceNote::count());

        $this->artisan('items:ip-clearance-note', $args)->expectsOutputToContain('Note added to 2 entries.')->assertSuccessful();
        $this->artisan('items:ip-clearance-note', $args)->expectsOutputToContain('Note added to 0 entries. 2 already had this exact note')->assertSuccessful();

        foreach ([$a, $b] as $entry) {
            $fresh = $entry->fresh();
            $this->assertSame(
                ['cleared', 'test', 'Admin', 'Admin', 'invalidated', $entry->voided_at->toIso8601String()],
                [$fresh->decision, $fresh->reference, $fresh->decided_by_name, $fresh->voided_by_name, $fresh->void_reason, $fresh->voided_at->toIso8601String()],
                'the entry is not changed',
            );
            $note = $fresh->notes->sole();
            $this->assertSame([self::NOTE, 'Romulo Oliveira'], [$note->note, $note->written_by_name]);
        }
        $this->assertSame('pending', Item::where('code', 'C-01-001')->value('ip_clearance'), 'a note is not an IP decision');

        $this->assertSame(0, Artisan::call('items:ip-history'));
        $output = Artisan::output();
        $this->assertStringContainsString('Correction notes', $output);
        $this->assertStringContainsString('Developer test entries.', $output);
        $this->assertStringContainsString('invalidated', $output);

        $this->actingAs($this->writer)->get(route('staff.items.show', 'C-01-001'))
            ->assertSee('Correction note by Romulo Oliveira')->assertSee(self::NOTE)
            ->assertSee('voided by Admin')->assertSee('invalidated');
    }

    public function test_a_missing_entry_number_writes_nothing(): void
    {
        [$a] = $this->seedVoidTestEntries();

        $this->artisan('items:ip-clearance-note', ['entries' => [(string) $a->id, '999999'], '--by' => 'writer@example.com', '--note' => self::NOTE])
            ->expectsOutputToContain('No IP clearance entry with number 999999')->assertFailed();
        $this->assertSame(0, IpClearanceNote::count());
    }

    public function test_only_an_admin_with_a_persons_name_writes_a_note(): void
    {
        $entries = $this->seedVoidTestEntries();
        $workflow = app(ItemWorkflow::class);

        $this->artisan('items:ip-clearance-note', ['entries' => [(string) $entries[0]->id], '--by' => 'ops@example.com', '--note' => self::NOTE])
            ->expectsOutputToContain('does not identify a person')->assertFailed();

        try {
            $workflow->noteIpClearances($entries, User::factory()->role(StaffRole::FairnessReviewer)->create(['name' => 'Yamile Perez']), self::NOTE);
            $this->fail('Only admin writes a note.');
        } catch (AuthorizationException) {
        }

        try {
            $workflow->noteIpClearances($entries, $this->writer, '   ');
            $this->fail('An empty note is refused.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('note', $e->errors());
        }
        $this->assertSame(0, IpClearanceNote::count());
    }

    public function test_a_note_is_final_and_its_entry_cannot_be_deleted(): void
    {
        $entries = $this->seedVoidTestEntries();
        app(ItemWorkflow::class)->noteIpClearances($entries, $this->writer, self::NOTE);
        $note = IpClearanceNote::firstOrFail();
        $row = fn () => DB::table('ip_clearance_notes')->where('id', $note->id);

        $this->assertRefused(fn () => $row()->update(['note' => 'changed later']));
        $this->assertRefused(fn () => $row()->update(['written_by_name' => 'Someone else']));
        $this->assertRefused(fn () => $row()->delete());
        $this->assertRefused(fn () => DB::table('ip_clearances')->where('id', $note->ip_clearance_id)->delete());
        $this->assertSame(self::NOTE, $row()->value('note'));

        $this->expectException(LogicException::class);
        $note->delete();
    }

    public function test_removing_the_writers_account_keeps_the_name_on_the_note(): void
    {
        $entries = $this->seedVoidTestEntries();
        app(ItemWorkflow::class)->noteIpClearances($entries, $this->writer, self::NOTE);

        $this->artisan('staff:remove', ['email' => 'writer@example.com']);

        $this->assertSame([null, 'Romulo Oliveira'], [IpClearanceNote::first()->written_by, IpClearanceNote::first()->written_by_name]);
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
