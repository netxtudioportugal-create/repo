<?php

namespace Tests\Feature;

use App\Enums\ItemStatus;
use App\Enums\StaffRole;
use App\Models\Item;
use App\Models\ItemResponse;
use App\Models\ItemStatusChange;
use App\Models\PracticeSession;
use App\Models\User;
use App\Services\ItemWorkflow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Testing\PendingCommand;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Retiring the ten prototype items (A-01 to E-02) before the pilot. */
class RetireItemsTest extends TestCase
{
    private const PROTOTYPES = ['A-01', 'A-02', 'B-01', 'B-02', 'C-01', 'C-02', 'D-01', 'D-02', 'E-01', 'E-02'];

    private function admin(): User
    {
        return User::factory()->create(['role' => StaffRole::Admin, 'email' => 'admin@example.com']);
    }

    private function retirePrototypes(array $extra = []): PendingCommand
    {
        return $this->artisan('items:retire', ['--prototypes' => true, '--by' => 'admin@example.com', '--note' => 'Prototype item replaced by batch content before the pilot.'] + $extra);
    }

    public function test_prototypes_are_retired_from_any_status_and_logged(): void
    {
        $this->seedBank();
        $admin = $this->admin();
        $this->release('B-01');
        Item::where('code', 'A-01')->update(['status' => ItemStatus::BcbaReview->value]);

        $this->retirePrototypes()->assertSuccessful();

        $this->assertSame(10, Item::whereIn('code', self::PROTOTYPES)->where('status', 'retired')->count());
        $this->assertSame(0, Item::whereNotIn('code', self::PROTOTYPES)->where('status', 'retired')->count());
        $change = Item::where('code', 'B-01')->first()->statusChanges()->first();
        $this->assertSame(['released', 'retired', $admin->id], [$change->from_status, $change->to_status, $change->user_id]);
        $this->assertStringContainsString('before the pilot', $change->note);
    }

    public function test_retired_prototypes_leave_candidate_and_staff_views_and_domain_b_keeps_only_the_new_items(): void
    {
        $this->seedBank();
        $this->admin();
        $this->release('B-01', 'B-01-001');

        $this->retirePrototypes()->assertSuccessful();

        $this->assertSame(['B-01-001'], Item::availableTo(false)->pluck('code')->all());
        $this->assertSame(0, Item::availableTo(true)->whereIn('code', self::PROTOTYPES)->count());
        $this->assertEqualsCanonicalizing(
            ['B-01-001', 'B-01-002', 'B-01-003', 'B-02-001', 'B-02-002', 'B-03-001', 'B-03-002', 'B-03-003'],
            Item::availableTo(true)->whereHas('domain', fn ($q) => $q->where('code', 'B'))->pluck('code')->all(),
        );

        $this->learner();
        $this->post(route('practice.domain', 'B'));
        $this->assertSame(['B-01-001'], PracticeSession::sole()->sessionItems()->with('item')->get()->pluck('item.code')->all());
    }

    public function test_responses_already_given_are_kept(): void
    {
        $this->seedBank();
        $this->admin();
        $this->release('B-01');
        $this->learner();
        $this->post(route('practice.domain', 'B'));
        $session = PracticeSession::sole();
        $this->get(route('practice.question', [$session, 1]));
        $this->post(route('practice.answer', [$session, 1]), ['option' => 'A', 'action' => 'check']);
        $this->assertSame(1, ItemResponse::count());

        $this->retirePrototypes()->assertSuccessful();

        $this->assertSame(1, ItemResponse::count());
    }

    public function test_an_import_never_brings_a_retired_item_back(): void
    {
        $this->seedBank();
        $this->admin();
        $this->retirePrototypes()->assertSuccessful();
        $bank = $this->readJson(config('examprep.items_file'));
        $bank['masters'][0]['stem'] .= ' (edited)';
        $bank['masters'][0]['master_version'] = 2;

        $report = $this->importFile($bank);

        $this->assertCount(10, $report['masters']['skipped']);
        $this->assertCount(40, $report['languages']['skipped']);
        $item = Item::where('code', 'A-01')->first();
        $this->assertSame([ItemStatus::Retired, 1, 1], [$item->status, $item->master_version, $item->version]);
    }

    public function test_only_an_admin_retires_and_a_note_is_required(): void
    {
        $this->seedBank();
        $workflow = app(ItemWorkflow::class);
        $item = Item::where('code', 'A-01')->first();

        foreach ([StaffRole::BcbaReviewer, StaffRole::Tester, StaffRole::LanguageReviewer] as $role) {
            try {
                $workflow->retire($item, User::factory()->create(['role' => $role]), 'Prototype.');
                $this->fail("{$role->value} must not retire items.");
            } catch (AuthorizationException) {
            }
        }

        $this->expectException(ValidationException::class);
        $workflow->retire($item, $this->admin(), ' ');
    }

    public function test_command_checks_its_input_and_is_safe_to_rerun(): void
    {
        $this->seedBank();
        User::factory()->create(['role' => StaffRole::Tester, 'email' => 'tester@example.com']);

        $this->artisan('items:retire', ['--by' => 'admin@example.com'])->assertFailed();
        $this->artisan('items:retire', ['codes' => ['A-01', 'Z-99'], '--by' => 'tester@example.com', '--note' => 'x'])->assertFailed();
        $this->artisan('items:retire', ['--prototypes' => true, '--by' => 'tester@example.com', '--note' => 'x'])->assertFailed();
        $this->assertSame(0, Item::where('status', 'retired')->count());

        $this->admin();
        $this->artisan('items:retire', ['--prototypes' => true, '--by' => 'admin@example.com'])->assertFailed(); // no note
        $this->retirePrototypes(['--dry-run' => true])->expectsOutputToContain('Dry run')->assertSuccessful();
        $this->assertSame(0, Item::where('status', 'retired')->count());

        $this->retirePrototypes()->expectsOutputToContain('10 item(s) retired')->assertSuccessful();
        $this->retirePrototypes()->expectsOutputToContain('0 item(s) retired')->assertSuccessful();
        $this->assertSame(10, ItemStatusChange::where('to_status', 'retired')->count(), 'a re-run logs nothing new');
    }

    public function test_admin_retires_one_item_from_the_review_page(): void
    {
        $this->seedBank();
        $admin = $this->admin();
        $item = Item::where('code', 'B-02')->first();

        $this->actingAs($admin)->get(route('staff.items.show', $item))->assertSee('Retire item');
        $this->actingAs($admin)->post(route('staff.items.transition', $item), [
            'direction' => 'retire', 'note' => 'Duplicate of B-02-001.', 'version' => $item->version,
        ])->assertRedirect(route('staff.items.show', $item));

        $this->assertSame(ItemStatus::Retired, $item->fresh()->status);
        $this->actingAs(User::factory()->create(['role' => StaffRole::BcbaReviewer]))
            ->get(route('staff.items.show', 'B-01'))->assertDontSee('Retire item');
    }
}
