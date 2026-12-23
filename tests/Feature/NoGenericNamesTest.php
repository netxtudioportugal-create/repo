<?php

namespace Tests\Feature;

use App\Enums\LanguageStatus;
use App\Enums\StaffRole;
use App\Models\IpClearance;
use App\Models\Item;
use App\Models\ItemTranslation;
use App\Models\RecorderNote;
use App\Models\User;
use App\Services\FairnessDecisions;
use App\Services\ItemWorkflow;
use App\Services\LanguageReview;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** New records save only people's names: never "Admin", a role ("Revisor BCBA") or "console". */
class NoGenericNamesTest extends TestCase
{
    public function test_role_words_in_english_and_portuguese_are_not_a_persons_name(): void
    {
        foreach (['Admin', 'Revisor BCBA', 'Revisor de equidade', 'Leitor', 'Test User', 'Administrador Geral', 'BCBA Reviewer', 'console', 'admin@example.com', 'Rômulo'] as $name) {
            $this->assertFalse(User::isPersonalName($name), $name);
        }
        foreach (['Rômulo Oliveira', 'Americo Silva', 'Americo Silva, MS, BCBA, IBA', 'Yamile Diaz Yut', 'Yevheniia Lobas'] as $name) {
            $this->assertTrue(User::isPersonalName($name), $name);
        }
    }

    public function test_status_changes_and_language_reviews_need_a_persons_name(): void
    {
        $this->seedBank();
        $item = Item::where('code', 'B-03-002')->first();
        $status = $item->status;

        $bcba = User::factory()->role(StaffRole::Admin)->create(['name' => 'Revisor BCBA']);
        $this->assertNameRefused(fn () => app(ItemWorkflow::class)->retire($item, $bcba, 'x'));
        $this->assertSame($status, $item->fresh()->status);
        $this->assertSame(0, $item->statusChanges()->where('user_id', $bcba->id)->count());

        $reviewer = User::factory()->role(StaffRole::LanguageReviewer)->create(['name' => 'Revisor de idioma']);
        $record = ItemTranslation::where('locale', '!=', 'en-US')->firstOrFail();
        $was = $record->language_reviewer;
        $this->assertNameRefused(fn () => app(LanguageReview::class)->decide($record, $reviewer, LanguageStatus::Approved));
        $this->assertSame($was, $record->fresh()->language_reviewer);
    }

    public function test_the_ip_export_is_logged_under_a_persons_name_only(): void
    {
        $this->seedBank();
        User::factory()->role(StaffRole::Admin)->create(['name' => 'Admin', 'email' => 'ops@example.com']);

        $this->artisan('items:export-ip', ['--stdout' => true, '--domains' => 'C'])->expectsOutputToContain('Give the email of an admin account')->assertFailed();
        $this->artisan('items:export-ip', ['--stdout' => true, '--domains' => 'C', '--by' => 'ops@example.com'])->expectsOutputToContain('Nothing was exported')->assertFailed();
        $this->assertSame(0, DB::table('ip_review_exports')->count());
    }

    public function test_an_import_file_must_name_a_person_who_signed(): void
    {
        $fairness = $this->pilotStep(1, 'fairness-f-a-b-v1')['fairness'];
        $fairness['rounds'][0]['signed_by'] = 'Revisor de equidade';

        try {
            app(FairnessDecisions::class)->record($fairness);
            $this->fail('A role name as signer is refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('"Revisor de equidade" does not identify a person', implode(' ', $e->validator->errors()->all()));
        }
    }

    public function test_a_second_recorder_note_is_added_only_on_purpose(): void
    {
        $this->seedBank();
        $romulo = User::factory()->role(StaffRole::Admin)->create(['name' => 'Rômulo Oliveira', 'email' => 'romulo@example.com']);
        $entry = app(ItemWorkflow::class)->recordIpClearance(Item::where('code', 'B-03-002')->first(), $romulo, 'cleared', 'x');
        $args = ['kind' => 'ip-entry', 'refs' => [(string) $entry->id], '--recorded-by' => 'Rômulo Oliveira', '--by' => 'romulo@example.com'];

        $this->artisan('records:recorded-by', $args)->assertSuccessful();
        $this->artisan('records:recorded-by', ['--recorded-by' => 'Romulo Oliveira'] + $args)
            ->expectsOutputToContain('already has a recorder note')->assertFailed();
        $this->assertSame(1, RecorderNote::count());

        $this->artisan('records:recorded-by', ['--recorded-by' => 'Romulo Oliveira', '--additional' => true] + $args)->assertSuccessful();
        $this->assertSame(2, RecorderNote::count());
        $this->assertSame(1, IpClearance::count());
    }

    private function assertNameRefused(\Closure $action): void
    {
        try {
            $action();
            $this->fail('A name that does not identify a person is refused.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('name', $e->errors());
        }
    }
}
