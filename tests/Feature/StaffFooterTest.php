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

        $this->assertStringContainsString('Item C-01-001, versão 1, tarefa C.1', $page);
        $this->assertStringContainsString('Rascunho. Revisão de BCBA: pendente. Revisão de equidade: aprovada. Liberação de PI: pendente.', $page);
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
}
