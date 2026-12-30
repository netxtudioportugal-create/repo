<?php

namespace Tests\Feature;

use App\Models\FairnessReview;
use App\Models\Item;
use Tests\TestCase;

/** Domain E, batch 1: fingerprints from the locked file, E-03-001 target misconception, written authorization. */
class DomainEImportTest extends TestCase
{
    private const FP = [
        'E-01-001' => 'a389ec2898d32f6ef02d3263de7e76f47b947e8eba4bbe533b7c2d04d5c05b63',
        'E-02-001' => 'cb7d5bca64b68e97ff1b05be219b966a98925f8a955580b417b8832b1787e4ce',
        'E-03-001' => 'f022e14aca97a26e7c984f9a82ff95b2abe34541c46cb00d499205f841343264',
        'E-04-001' => '68ffccdb21d7e00e59e35e1441d8f13386fa30f65757ad2d7b43c2c4e94169d4',
    ];

    private const TEXT = [
        'E-01-001' => 'df85afb65d6884ae2de6bbfcad52bc2732f6ba9ad04d1dcc7d39c8dbd605b694',
        'E-02-001' => 'c429141f180eb8baf36010a16da210bf26edb91a313bac6c4b1c51596d2fe09c',
        'E-03-001' => '83a4236cf214ee3d9d38ea78795c0dddc4b52cc96014f3e7efa5d31a42e7349c',
        'E-04-001' => '56b495829d34335ed57e99d47891e268319841cd63774b8507b2c0620fac330f',
    ];

    public function test_the_dry_run_recomputes_the_four_approved_fingerprints_and_writes_nothing(): void
    {
        $this->seedTaxonomy();

        $run = $this->artisan('pilot:import', ['--batch' => 'domain-e', '--step' => 2, '--dry-run' => true])
            ->expectsOutputToContain('Dry run: nothing was written.')
            ->expectsOutputToContain('The real run needs the written authorization');
        foreach (self::FP as $code => $fp) {
            $run->expectsOutputToContain("{$code}: key ");
        }
        $run->assertSuccessful();
        $this->assertSame(0, Item::where('code', 'like', 'E-0_-001')->count());
    }

    public function test_the_real_import_waits_for_the_written_authorization(): void
    {
        $this->seedTaxonomy();

        $this->artisan('pilot:import', ['--batch' => 'domain-e', '--step' => 2])->expectsOutputToContain('Not written')->assertFailed();
        $this->assertSame(0, Item::where('code', 'like', 'E-0_-001')->count());

        foreach ([2, 3, 5] as $step) {
            $this->authorizeStep('domain-e', $step, ['authorized_by' => 'Rômulo Oliveira', 'authorized_on' => '2026-12-29', 'reference' => 'Test authorization']);
            $this->artisan('pilot:import', ['--batch' => 'domain-e', '--step' => $step])->assertSuccessful();
        }

        $items = Item::where('code', 'like', 'E-0_-001')->with('translations', 'fairnessReviews', 'ipClearances', 'versions')->orderBy('code')->get();
        $this->assertSame(array_keys(self::FP), $items->pluck('code')->all());
        foreach ($items as $item) {
            $this->assertSame(self::TEXT[$item->code], $item->textSha256());
            $this->assertSame(self::FP[$item->code], $item->versions->first()->snapshot['full_record']['approved_fingerprint'] ?? null);
            $this->assertSame(['draft', 'pending', 1], [$item->status->value, $item->ip_clearance instanceof \BackedEnum ? $item->ip_clearance->value : $item->ip_clearance, $item->fairnessReviews->count()]);
            $this->assertCount(4, $item->currentTranslations()->reject(fn ($t) => $t->locale === 'en-US')->filter(fn ($t) => $t->language_status->value === 'approved'));
        }
        // Target misconception from the locked file; keys unchanged.
        $this->assertSame(['E-01-001' => ['D', 'A'], 'E-02-001' => ['B', 'D'], 'E-03-001' => ['A', 'B'], 'E-04-001' => ['C', 'A']],
            $items->mapWithKeys(fn ($i) => [$i->code => [$i->key, $i->target_misconception]])->all());
        $this->assertSame(4, FairnessReview::whereIn('item_id', $items->pluck('id'))->where('decision', 'approve')->count());
    }
}
