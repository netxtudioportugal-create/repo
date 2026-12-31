<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\ItemTranslation;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** items:export-text: the stored text of named items, to compare with the approved text. */
class ExportItemTextTest extends TestCase
{
    private function export(string ...$codes): array
    {
        $path = storage_path('framework/testing/item-text.csv');
        $this->artisan('items:export-text', ['items' => $codes, '--path' => $path])->assertSuccessful();

        $file = fopen($path, 'r');
        fread($file, 3); // BOM
        $header = fgetcsv($file, null, ',', '"', '');
        $rows = [];
        while ($row = fgetcsv($file, null, ',', '"', '')) {
            $rows[] = array_combine($header, $row);
        }
        fclose($file);

        return $rows;
    }

    public function test_one_row_per_item_and_locale_and_blank_question_in_rationale_only_records(): void
    {
        $this->seedBank();
        $before = [DB::table('items')->orderBy('id')->get()->toJson(), DB::table('item_translations')->orderBy('id')->get()->toJson()];

        $rows = $this->export('C-01-001', 'F-01-001');

        $this->assertCount(10, $rows);
        $this->assertSame(['en-US', 'pt-BR', 'es-419', 'uk-UA', 'ru-UA'], array_column(array_slice($rows, 0, 5), 'locale'));

        foreach ($rows as $r) {
            $item = Item::where('code', $r['item_code'])->first();
            $t = $item->currentTranslations()->get($r['locale']);
            $key = $item->getAttribute('key');

            $this->assertSame([(string) $item->master_version, (string) $item->version, $key], [$r['master_version'], $r['content_revision'], $r['canonical_key']]);
            $this->assertSame([$item->textSha256(), $item->content_hash], [$r['text_sha256'], $r['content_hash']]);
            $this->assertSame((string) $t->stem, $r['stem']);
            $this->assertSame($t->rationale, $r['rationale_'.strtolower($key)]);

            if ($r['locale'] === 'en-US') {
                $text = implode("\n", array_map(fn ($c) => $r[$c], ['stem', 'option_a', 'option_b', 'option_c', 'option_d', 'rationale_a', 'rationale_b', 'rationale_c', 'rationale_d']));
                $this->assertSame(hash('sha256', $text), $r['text_sha256']);
                $this->assertSame($r['option_'.strtolower($key)], $r['canonical_key_option_en']);
            } else {
                $this->assertSame([(string) $t->version, (string) $t->source_master_version, $t->language_status->value], [$r['translation_version'], $r['source_master_version'], $r['language_status']]);
            }
        }

        foreach (collect($rows)->where('item_code', 'C-01-001')->where('locale', '!=', 'en-US') as $r) {
            $this->assertSame(['', '', '', '', ''], [$r['stem'], $r['option_a'], $r['option_b'], $r['option_c'], $r['option_d']]);
        }

        $this->assertSame($before, [DB::table('items')->orderBy('id')->get()->toJson(), DB::table('item_translations')->orderBy('id')->get()->toJson()]);
    }

    public function test_a_missing_translation_is_shown_as_missing_and_not_filled(): void
    {
        $this->seedBank();
        $item = Item::where('code', 'F-01-001')->first();
        ItemTranslation::where('item_id', $item->id)->where('locale', 'pt-BR')->delete();

        $row = collect($this->export('F-01-001'))->firstWhere('locale', 'pt-BR');

        $this->assertSame(['NO RECORD', '', '', ''], [$row['record'], $row['stem'], $row['option_a'], $row['rationale_a']]);
    }

    public function test_an_unknown_code_exports_nothing(): void
    {
        $this->seedBank();

        $this->artisan('items:export-text', ['items' => ['C-01-001', 'X-99-999'], '--stdout' => true])
            ->expectsOutputToContain('Not found: X-99-999. Nothing was exported.')->assertFailed();
    }
}
