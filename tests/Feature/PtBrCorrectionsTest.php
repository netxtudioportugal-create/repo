<?php

namespace Tests\Feature;

use App\Enums\LanguageStatus;
use App\Enums\StaffRole;
use App\Models\Item;
use App\Models\ItemTranslation;
use App\Models\User;
use App\Services\LanguageCorrections;
use App\Services\LanguageReview;
use App\Services\PilotEvidence;
use App\Services\TerminologyImporter;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * pt-BR corrections and language approvals, import file v1 (2026-11-27),
 * applied on top of staging as it is now: Ethics steps 3 to 6 and Domain B
 * steps 1 to 3 imported, prototypes retired.
 */
class PtBrCorrectionsTest extends TestCase
{
    private function seedStaging(): void
    {
        $this->seedTaxonomy();
        app(TerminologyImporter::class)->import(array_map(fn ($f) => $this->readJson($f), glob(config('examprep.terminology.path').'/*.json')));
        $this->importFile($this->readJson(config('examprep.items_file')));
        foreach ([3, 4, 5, 6] as $step) {
            $this->importFile($this->pilotStep($step));
        }
        app(TerminologyImporter::class)->import($this->pilotStep(1, 'domain-b')['terminology']);
        foreach ([2, 3] as $step) {
            $this->importFile($this->pilotStep($step, 'domain-b'));
        }
        Item::whereIn('code', ['A-01', 'A-02', 'B-01', 'B-02', 'C-01', 'C-02', 'D-01', 'D-02', 'E-01', 'E-02'])->update(['status' => 'retired']);
    }

    private function file(): array
    {
        return $this->pilotStep(1, 'ptbr-corrections-v1')['corrections'];
    }

    private function applyFile(?array $file = null): array
    {
        return app(LanguageCorrections::class)->apply($file ?? $this->file());
    }

    private function record(string $code, string $locale, ?int $version = null): ItemTranslation
    {
        $q = ItemTranslation::whereHas('item', fn ($q) => $q->where('code', $code))->where('locale', $locale);

        return $version ? $q->where('version', $version)->sole() : $q->orderByDesc('version')->first();
    }

    private function protectedSnapshot(): array
    {
        return [
            DB::table('items')->orderBy('id')->get()->toJson(),
            DB::table('item_translations')->whereIn('locale', ['en-US', 'uk-UA', 'ru-UA'])->orderBy('id')->get()->toJson(),
        ];
    }

    public function test_text_changes_create_one_new_version_per_record_with_only_those_fields_replaced(): void
    {
        $this->seedStaging();
        $old = $this->record('B-02-001', 'pt-BR');

        $report = $this->applyFile();

        $this->assertEqualsCanonicalizing(['B-02-001|pt-BR|v2', 'F-04-001|pt-BR|v2', 'F-08-003|pt-BR|v2'], $report['versions']['created']);

        $new = $this->record('B-02-001', 'pt-BR');
        $this->assertSame(2, $new->version);
        $this->assertSame('Apresentar um modelo da resposta correta e, em seguida, apresentar o mesmo item novamente', $new->options['A']);
        $this->assertStringStartsWith('Apresentar um modelo da resposta transforma', $new->option_rationales['A']);
        $this->assertSame($old->stem, $new->stem);
        $this->assertSame($old->rationale, $new->rationale);
        foreach (['B', 'C', 'D'] as $label) {
            $this->assertSame($old->options[$label], $new->options[$label]);
            $this->assertSame($old->option_rationales[$label] ?? null, $new->option_rationales[$label] ?? null);
        }
        $this->assertSame(['A', 'B', 'C', 'D'], array_keys($new->options), 'option order unchanged');
        $this->assertSame([LanguageStatus::Approved, 'Americo Silva', '2026-11-27', 1],
            [$new->language_status, $new->language_reviewer, $new->language_reviewed_on->toDateString(), $new->source_master_version]);
        $this->assertStringContainsString('apresentar um modelo da resposta', $new->language_notes);

        // The old version stays in history, as it was.
        $this->assertSame(['Modelar a resposta correta e, em seguida, apresentar o mesmo item novamente', LanguageStatus::Approved],
            [$this->record('B-02-001', 'pt-BR', 1)->options['A'], $this->record('B-02-001', 'pt-BR', 1)->language_status]);

        $f04 = $this->record('F-04-001', 'pt-BR');
        $this->assertSame('O supervisor envia a definição por e-mail e pede ao RBT que confirme o recebimento', $f04->options['A']);
        $this->assertStringStartsWith('O supervisor explica o procedimento, apresenta um modelo dele', $f04->options['B']);
        $this->assertStringContainsString('modelação', $f04->rationale, 'rationale B keeps "modelação"');
        $this->assertSame('2026-11-27', $f04->language_reviewed_on->toDateString());

        $f08 = $this->record('F-08-003', 'pt-BR');
        $this->assertSame('Dar os presentes a outras pessoas não altera o padrão repetido de aceitá-los.', $f08->option_rationales['D']);
        $this->assertSame('2026-11-14', $f08->language_reviewed_on->toDateString());
    }

    public function test_the_28_ethics_approvals_are_set_and_no_current_record_is_stale(): void
    {
        $this->seedStaging();

        $report = $this->applyFile();

        // 26 set here; the two pt-BR records with a new version already carry their approval.
        $this->assertCount(26, $report['statuses']['updated']);
        $this->assertEqualsCanonicalizing(['F-04-001|pt-BR|v2', 'F-08-003|pt-BR|v2'], $report['statuses']['unchanged']);
        foreach (Item::whereHas('domain', fn ($q) => $q->where('code', 'F'))->with('translations')->get() as $item) {
            foreach (['pt-BR', 'es-419'] as $locale) {
                $t = $item->currentTranslations()->get($locale);
                $expectVersion = $locale === 'pt-BR' && in_array($item->code, ['F-04-001', 'F-08-003'], true) ? 2 : 1;
                $expectDate = $locale === 'pt-BR' && $item->code === 'F-04-001' ? '2026-11-27' : '2026-11-14';
                $this->assertSame([$expectVersion, LanguageStatus::Approved, 'Americo Silva', $expectDate],
                    [$t->version, $t->language_status, $t->language_reviewer, $t->language_reviewed_on->toDateString()], "{$item->code} {$locale}");
            }
        }
        $evidence = app(PilotEvidence::class)->collect(null);
        $this->assertSame([0, 0, 0, 0], array_column($evidence['languages'], 'stale'), 'no stale current record');
    }

    public function test_english_masters_uk_ua_and_ru_ua_are_not_touched(): void
    {
        $this->seedStaging();
        $before = $this->protectedSnapshot();

        $report = $this->applyFile();

        $this->assertSame($before, $this->protectedSnapshot());
        $this->assertNotContains(false, $report['untouched']);
        $this->assertSame(['draft'], Item::whereIn('code', ['B-02-001', 'F-04-001', 'F-08-003'])->pluck('status')->map->value->unique()->values()->all());
    }

    public function test_a_mismatching_current_text_stops_everything(): void
    {
        $this->seedStaging();
        $file = $this->file();
        $file['text_changes'][2]['current_text'] = 'O supervisor envia a definição por email e pede ao RBT que confirme o recebimento';
        $rows = ItemTranslation::count();

        try {
            $this->applyFile($file);
            $this->fail('Expected the file to be rejected.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('not the expected current text', implode(' ', array_merge(...array_values($e->errors()))));
        }

        $this->assertSame($rows, ItemTranslation::count());
        $this->assertSame(LanguageStatus::Draft, $this->record('F-01-001', 'pt-BR')->language_status, 'status changes are rolled back too');
    }

    public function test_current_text_is_compared_after_unicode_nfc(): void
    {
        $this->seedStaging();
        $file = $this->file();
        // "definição" with a decomposed ç and ã (NFD): same text after NFC.
        $file['text_changes'][2]['current_text'] = \Normalizer::normalize($file['text_changes'][2]['current_text'], \Normalizer::FORM_D);

        $this->applyFile($file);

        $this->assertSame(2, $this->record('F-04-001', 'pt-BR')->version);
    }

    public function test_running_again_changes_nothing(): void
    {
        $this->seedStaging();
        $this->applyFile();
        $rows = DB::table('item_translations')->orderBy('id')->get()->toJson();

        $report = $this->applyFile();

        $this->assertSame([], $report['versions']['created']);
        $this->assertCount(3, $report['versions']['unchanged']);
        $this->assertSame([], $report['statuses']['updated']);
        $this->assertCount(28, $report['statuses']['unchanged']);
        $this->assertSame($rows, DB::table('item_translations')->orderBy('id')->get()->toJson());
    }

    public function test_a_decision_taken_by_a_language_reviewer_in_staging_stands(): void
    {
        $this->seedStaging();
        $reviewer = User::factory()->create(['role' => StaffRole::LanguageReviewer, 'name' => 'Americo Silva']);
        app(LanguageReview::class)->decide($this->record('F-09-001', 'es-419'), $reviewer, LanguageStatus::InLanguageReview, 'Checking one term.');

        $report = $this->applyFile();

        $this->assertCount(1, $report['statuses']['kept_reviewer_decision']);
        $this->assertSame(LanguageStatus::InLanguageReview, $this->record('F-09-001', 'es-419')->language_status);
    }

    public function test_an_older_step_rerun_does_not_undo_the_corrections(): void
    {
        $this->seedStaging();
        $this->applyFile();

        $this->importFile($this->pilotStep(6));
        $this->importFile($this->pilotStep(3, 'domain-b'));

        $this->assertSame([2, LanguageStatus::Approved], [$this->record('F-04-001', 'pt-BR')->version, $this->record('F-04-001', 'pt-BR')->language_status]);
        $this->assertSame([2, 'Apresentar um modelo da resposta correta e, em seguida, apresentar o mesmo item novamente'],
            [$this->record('B-02-001', 'pt-BR')->version, $this->record('B-02-001', 'pt-BR')->options['A']]);
        $this->assertSame(LanguageStatus::Approved, $this->record('F-01-001', 'es-419')->language_status);
    }

    public function test_corrections_to_en_us_or_stale_status_are_refused(): void
    {
        $this->seedStaging();
        $file = $this->file();
        $file['text_changes'][0]['locale'] = 'en-US';
        $file['language_status'][0]['language_status'] = 'stale';

        try {
            $this->applyFile($file);
            $this->fail('Expected the file to be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('text_changes.0', $e->errors());
            $this->assertArrayHasKey('language_status.0', $e->errors());
        }
    }

    public function test_command_and_evidence(): void
    {
        $this->seedStaging();

        $this->artisan('pilot:import', ['--batch' => 'ptbr-corrections-v1', '--step' => 1, '--dry-run' => true])
            ->expectsOutputToContain('Dry run')->assertSuccessful();
        $this->assertSame(1, $this->record('F-04-001', 'pt-BR')->version);

        $this->artisan('pilot:import', ['--batch' => 'ptbr-corrections-v1', '--step' => 1])
            ->expectsOutputToContain('new version: F-04-001|pt-BR|v2')
            ->expectsOutputToContain('unchanged: uk-UA records')
            ->expectsOutputToContain('Earlier versions')
            ->assertSuccessful();
    }
}
