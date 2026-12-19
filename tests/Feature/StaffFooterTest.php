<?php

namespace Tests\Feature;

use App\Enums\ItemStatus;
use App\Enums\StaffRole;
use App\Models\Item;
use App\Models\PracticeSession;
use App\Models\User;
use App\Services\ItemWorkflow;
use Tests\TestCase;

/** The staff test view footer shows each item's real review state, not fixed text. */
class StaffFooterTest extends TestCase
{
    private function footer(string $locale, string $domain = 'C'): string
    {
        Item::whereIn('code', ['C-01', 'C-02'])->update(['status' => 'retired']);
        $this->learner();
        $this->actingAs(User::factory()->role(StaffRole::Tester)->create());
        $this->post(route('locale'), ['locale' => $locale]);
        $this->post(route('practice.domain', $domain));

        return $this->get(route('practice.question', [PracticeSession::latest('started_at')->first(), 1]))->getContent();
    }

    public function test_fairness_recorded_shows_approved_and_the_rest_pending(): void
    {
        $this->seedBank();

        $page = $this->footer('pt-BR');

        $this->assertStringContainsString('Item C-01-001, master v1, revisão 1, tarefa C.1', $page);
        $this->assertStringContainsString('Rascunho. Revisão de BCBA: aprovada (Content Review and Lock, signed 2026-12-03). Revisão de equidade: aprovada. Liberação de PI: pendente.', $page);
        $this->assertStringNotContainsString('revisão de equidade e liberação de PI pendentes', $page);
    }

    public static function locales(): array
    {
        return [
            'en-US' => ['en-US', 'Approved. BCBA review: done. Fairness review: approved. IP clearance: cleared.'],
            'pt-BR' => ['pt-BR', 'Aprovado. Revisão de BCBA: concluída. Revisão de equidade: aprovada. Liberação de PI: concedida.'],
            'es-419' => ['es-419', 'Aprobado. Revisión de BCBA: completada. Revisión de equidad: aprobada. Autorización de PI: otorgada.'],
            'uk-UA' => ['uk-UA', 'Схвалено. Перевірка BCBA: завершено. Перевірка на неупередженість: схвалено. Погодження IP: надано.'],
            'ru-UA' => ['ru-UA', 'Одобрено. Проверка BCBA: завершена. Проверка на непредвзятость: одобрено. Согласование IP: предоставлено.'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('locales')]
    public function test_the_line_follows_the_state_in_every_language(string $locale, string $text): void
    {
        $this->seedBank();
        $item = Item::where('code', 'C-01-001')->first();
        $item->update(['status' => ItemStatus::Approved]);
        app(ItemWorkflow::class)->recordIpClearance($item->fresh(), User::factory()->role(StaffRole::Admin)->create(), 'cleared', 'Memo');

        $this->assertStringContainsString($text, $this->footer($locale));
    }

    public function test_an_item_without_a_fairness_decision_shows_it_pending(): void
    {
        $this->seedBank();
        \App\Models\FairnessReview::query()->delete();

        $this->assertStringContainsString('Fairness review: pending.', $this->footer('en-US'));
    }

    public static function signedBcba(): array
    {
        return [
            'en-US' => ['en-US', 'BCBA review: approved (BCBA Review Record 2026-10-29, signed).'],
            'pt-BR' => ['pt-BR', 'Revisão de BCBA: aprovada (BCBA Review Record 2026-10-29, signed).'],
            'es-419' => ['es-419', 'Revisión de BCBA: aprobada (BCBA Review Record 2026-10-29, signed).'],
            'uk-UA' => ['uk-UA', 'Перевірка BCBA: схвалено (BCBA Review Record 2026-10-29, signed).'],
            'ru-UA' => ['ru-UA', 'Проверка BCBA: одобрена (BCBA Review Record 2026-10-29, signed).'],
        ];
    }

    /** A Domain F master signed in the BCBA Review Record shows approved with that reference, not pending. */
    #[\PHPUnit\Framework\Attributes\DataProvider('signedBcba')]
    public function test_a_signed_bcba_record_shows_approved_with_its_reference(string $locale, string $text): void
    {
        $this->seedBank();
        Item::where('domain_id', \App\Models\Domain::where('code', 'F')->value('id'))->where('code', '!=', 'F-01-001')->update(['status' => 'retired']);
        Item::whereIn('code', ['A-01', 'A-02', 'B-01', 'B-02', 'C-01', 'C-02', 'D-01', 'D-02', 'E-01', 'E-02'])->update(['status' => 'retired']);

        $page = $this->footer($locale, 'F');

        $this->assertStringContainsString('F-01-001', $page);
        $this->assertStringContainsString($text, $page);
    }

    public function test_the_signed_record_stops_counting_when_the_text_changes(): void
    {
        $this->seedBank();
        $item = Item::where('code', 'F-01-001')->with('translations')->first();
        $this->assertSame('approve', $item->reviewState()['bcba']);
        $this->assertSame('BCBA Review Record 2026-10-29, signed', $item->bcbaApproval()['reference']);

        $item->translations->firstWhere('locale', 'en-US')->update(['stem' => $item->translations->firstWhere('locale', 'en-US')->stem.' Changed.']);
        $item = $item->fresh('translations');
        $this->assertNull($item->bcbaApproval());
        $this->assertSame('pending', $item->reviewState()['bcba']);
    }

    public function test_a_lock_note_without_a_signed_record_stays_pending(): void
    {
        $this->seedBank();
        // Domain A notes name a lock and a fingerprint, but no signed record and no text hash.
        $item = Item::where('code', 'A-01-001')->with('translations')->first();
        $this->assertNull($item->bcbaApproval());
        $this->assertSame('pending', $item->reviewState()['bcba']);
    }

    public function test_the_line_names_master_version_and_revision_separately(): void
    {
        $this->seedBank();
        Item::where('domain_id', \App\Models\Domain::where('code', 'F')->value('id'))->where('code', '!=', 'F-02-001')->update(['status' => 'retired']);
        $item = Item::where('code', 'F-02-001')->first();
        $this->assertNotSame($item->master_version, $item->version, 'the seed gives F-02-001 a master version other than its revision');

        $page = $this->footer('en-US', 'F');

        $this->assertStringContainsString("Item F-02-001, master v{$item->master_version}, revision {$item->version}, task F.2", $page);
        $this->assertStringNotContainsString('version '.$item->version.',', $page);
    }
}
