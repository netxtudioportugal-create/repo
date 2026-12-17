<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\ItemTranslation;
use App\Services\TerminologyImporter;
use Tests\TestCase;

/** Domain D, batch 1, all locales v2: 7 English masters and 28 rationale-only translations. */
class DomainDImportTest extends TestCase
{
    private const TEXT_SHA256 = [
        'D-01-001' => 'b301d6b7c920a9423ca3211e20c156736f38e60e3ef66732f9c033290a59c1e2',
        'D-02-001' => '18ba4cca0c6e25b6ef9cb4c8fe2dbe432979e56a347afdd9431b472f220e19a1',
        'D-03-001' => '0019e6aa09331d5927d8b2ae10ab43c3a93282bfe8d36f9bbdb743dabdcacb3c',
        'D-04-001' => 'a215e83039be301690aa186fb9734681dbcb7210b4463c041e95cf3076c8f238',
        'D-05-001' => '8e57af02ded50c0293c4ddb0af9f07d1157cf5a0ec1daaba2e4255018ef89729',
        'D-06-001' => '470ef679e89325f3529bc21b4759a42b5c0a7a772eb4c68d3bffed2a0cec37c9',
        'D-07-001' => '4e0461725c51c5ff7f923e530418f7cbadd6b6a7bb1aa06f16121c27a623725c',
    ];

    public function test_steps_2_and_3_import_the_masters_and_rationale_only_translations(): void
    {
        $this->seedTaxonomy();
        app(TerminologyImporter::class)->import(array_map(fn ($f) => $this->readJson($f), glob(config('examprep.terminology.path').'/*.json')));

        $this->artisan('pilot:import', ['--batch' => 'domain-d', '--step' => 2])->assertSuccessful();
        $this->artisan('pilot:import', ['--batch' => 'domain-d', '--step' => 3])->assertSuccessful();

        $items = Item::whereIn('code', array_keys(self::TEXT_SHA256))->with('translations', 'domain', 'task', 'fairnessReviews', 'ipClearances')->get()->keyBy('code');
        $this->assertCount(7, $items);
        $this->assertSame(['A' => 2, 'B' => 2, 'C' => 2, 'D' => 1], $items->countBy(fn ($i) => $i->getAttribute('key'))->sortKeys()->all());

        foreach ($items as $code => $item) {
            $this->assertSame(self::TEXT_SHA256[$code], $item->textSha256(), $code);
            $this->assertSame('D.'.(int) substr($code, 2, 2), $item->task->code);
            $this->assertSame(1, $item->master_version);
            $this->assertSame('draft', $item->status->value);
            $this->assertSame('pending', $item->reviewState()['ip']);
            $this->assertSame('pending', $item->reviewState()['fairness']);
            $this->assertNull($item->target_misconception);
            $this->assertSame(in_array($code, ['D-05-001', 'D-07-001'], true), $item->is_rule_dependent);
            $this->assertNull($item->cadence_months);

            $translations = $item->translations->where('locale', '!=', 'en-US');
            $this->assertCount(4, $translations);
            foreach ($translations as $t) {
                $this->assertTrue($t->isRationaleOnly(), "{$code} {$t->locale}");
                $this->assertSame('approved', $t->language_status->value);
            }
        }
        $this->assertNull($items['D-01-001']->source_ref);
        $this->assertSame('RBT Ethics Code (2.0) 2.05', $items['D-05-001']->source_ref);
        $this->assertSame(28, ItemTranslation::whereIn('item_id', $items->pluck('id'))->where('locale', '!=', 'en-US')->count());
    }
}
