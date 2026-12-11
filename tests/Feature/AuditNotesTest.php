<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\Item;
use App\Models\User;
use App\Services\PilotEvidence;
use Tests\TestCase;

/** Audit notes of 2026-12-07: record counts, release gate wording, dash in the task label. */
class AuditNotesTest extends TestCase
{
    public function test_language_record_total_is_split_into_master_texts_and_translations(): void
    {
        $this->seedBank();

        $counts = app(PilotEvidence::class)->collect(null)['counts'];

        $this->assertSame($counts['language_records'], $counts['of_which_en_us_master_texts'] + $counts['of_which_translations']);
        $this->assertSame(Item::count(), $counts['of_which_en_us_master_texts'], 'one en-US master text per item');
    }

    public function test_evidence_states_the_release_gate(): void
    {
        $this->seedBank();

        $this->artisan('pilot:evidence')->expectsOutputToContain('Release gate (EXAMPREP_RELEASE_GATE_OPEN): closed. Released items: none.')->assertSuccessful();

        config(['examprep.release_gate_open' => true]);
        $this->release('F-01-001');
        $this->artisan('pilot:evidence')->expectsOutputToContain('Release gate (EXAMPREP_RELEASE_GATE_OPEN): OPEN. Released items: F-01-001.')->assertSuccessful();
    }

    public function test_staff_pages_explain_an_open_gate_and_have_no_dash_in_the_task_label(): void
    {
        $this->seedBank();
        $admin = User::factory()->create(['role' => StaffRole::Admin]);

        $this->actingAs($admin)->get(route('staff.items.index'))->assertSee('Release is closed until the Launch Gate');
        config(['examprep.release_gate_open' => true]);
        $this->actingAs($admin)->get(route('staff.items.index'))->assertSee('Close it again unless the Launch Gate');

        $page = $this->actingAs($admin)->get(route('staff.items.show', 'A-01-001'))->assertSee('Task A.1 (Continuous measurement).')->getContent();
        $this->assertStringNotContainsString('A.1 –', $page);
        $preview = $this->actingAs($admin)->get(route('staff.items.preview', 'A-01-001'))->getContent();
        $this->assertStringNotContainsString('— <a', $preview);
    }
}
