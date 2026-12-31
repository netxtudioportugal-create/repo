<?php

namespace Tests\Feature;

use App\Models\FairnessReview;
use App\Models\Item;
use App\Models\ItemTranslation;
use Tests\TestCase;

/** Domain E, batch 1: fingerprints from the locked file, target misconceptions, the written authorization and its values. */
class DomainEImportTest extends TestCase
{
    private const FP = [
        'E-01-001' => 'a389ec2898d32f6ef02d3263de7e76f47b947e8eba4bbe533b7c2d04d5c05b63',
        'E-02-001' => 'cb7d5bca64b68e97ff1b05be219b966a98925f8a955580b417b8832b1787e4ce',
        'E-03-001' => 'f022e14aca97a26e7c984f9a82ff95b2abe34541c46cb00d499205f841343264',
        'E-04-001' => '68ffccdb21d7e00e59e35e1441d8f13386fa30f65757ad2d7b43c2c4e94169d4',
    ];

    private const HASH = [
        'E-01-001' => '35c4634adbf544ca6b4a97d151ae0f91b046f34d3c1c545ce143e27ce176a9e8',
        'E-02-001' => '1400525947844a4b24e872c1652f3bc75c927722fd7137e1b90ef25263e97d7a',
        'E-03-001' => '72ec1d76f70c19b8da810129cf527472bfae65227ee87d92ada41a548f6fa935',
        'E-04-001' => '87bf2ca31120e43cd44b106c307e8ebd683d8c0cd33dab542a4ff682703cee43',
    ];

    private const TEXT = [
        'E-01-001' => 'df85afb65d6884ae2de6bbfcad52bc2732f6ba9ad04d1dcc7d39c8dbd605b694',
        'E-02-001' => 'c429141f180eb8baf36010a16da210bf26edb91a313bac6c4b1c51596d2fe09c',
        'E-03-001' => '83a4236cf214ee3d9d38ea78795c0dddc4b52cc96014f3e7efa5d31a42e7349c',
        'E-04-001' => '56b495829d34335ed57e99d47891e268319841cd63774b8507b2c0620fac330f',
    ];

    /** Serve step 2 with another (or no) write_authorization. */
    private function stepTwoWith(?array $authorization): void
    {
        $dir = sys_get_temp_dir().'/domain-e-'.uniqid();
        mkdir($dir);
        foreach (glob(config('examprep.pilot.batches.domain-e.path').'/*.json') as $path) {
            copy($path, $dir.'/'.basename($path));
        }
        $file = $this->pilotStep(2, 'domain-e');
        unset($file['write_authorization']);
        if ($authorization) {
            $file['write_authorization'] = $authorization;
        }
        file_put_contents("{$dir}/step-2.json", json_encode($file, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        config(['examprep.pilot.batches.domain-e.path' => $dir]);
    }

    public function test_the_authorization_names_americo_and_the_values_of_the_authorized_dry_run(): void
    {
        $a = $this->pilotStep(2, 'domain-e')['write_authorization'];
        $this->assertSame(['Americo Silva, MS, BCBA, IBA', '2026-12-29'], [$a['authorized_by'], $a['authorized_on']]);
        $this->assertSame(self::FP, array_map(fn ($v) => $v['full_record_v1'], $a['expected']));
        $this->assertSame(self::HASH, array_map(fn ($v) => $v['content_hash'], $a['expected']));
    }

    public function test_the_dry_run_checks_the_authorized_values_and_writes_nothing(): void
    {
        $this->seedTaxonomy();

        $run = $this->artisan('pilot:import', ['--batch' => 'domain-e', '--step' => 2, '--dry-run' => true])
            ->expectsOutputToContain('every value equals the authorized values (4 records)');
        foreach (self::HASH as $code => $hash) {
            $run->expectsOutputToContain("content_hash {$hash}");
        }
        $run->expectsOutputToContain('Dry run: nothing was written.')->assertSuccessful();
        $this->assertSame(0, Item::where('code', 'like', 'E-0_-001')->count());
    }

    public function test_without_the_authorization_nothing_is_written(): void
    {
        $this->seedTaxonomy();
        $this->stepTwoWith(null);

        $this->artisan('pilot:import', ['--batch' => 'domain-e', '--step' => 2])->expectsOutputToContain('Not written')->assertFailed();
        $this->assertSame(0, Item::where('code', 'like', 'E-0_-001')->count());
    }

    public function test_a_value_other_than_the_authorized_one_stops_the_import(): void
    {
        $this->seedTaxonomy();
        $a = $this->pilotStep(2, 'domain-e')['write_authorization'];
        $a['expected']['E-02-001']['content_hash'] = '4e8d62f3845609e7632b9aa77b3237e972d8e9f19d4ca4fe6733a6a049f19d9f'; // E-02 without its target misconception
        $this->stepTwoWith($a);

        $this->artisan('pilot:import', ['--batch' => 'domain-e', '--step' => 2])
            ->expectsOutputToContain('Import rejected. Nothing was written.')
            ->expectsOutputToContain('E-02-001: content_hash would be 1400525947844a4b24e872c1652f3bc75c927722fd7137e1b90ef25263e97d7a, the authorization allows 4e8d62f3')
            ->assertFailed();
        $this->assertSame(0, Item::where('code', 'like', 'E-0_-001')->count());
    }

    public function test_the_authorized_import_stores_exactly_the_authorized_values(): void
    {
        $this->seedTaxonomy();

        $this->artisan('pilot:import', ['--batch' => 'domain-e', '--step' => 2])
            ->expectsOutputToContain('real run authorized by Americo Silva, MS, BCBA, IBA, 2026-12-29')->assertSuccessful();
        foreach ([3, 5] as $step) {
            $this->authorizeStep('domain-e', $step, ['authorized_by' => 'Rômulo Oliveira', 'authorized_on' => '2026-12-31', 'reference' => 'Test authorization']);
            $this->artisan('pilot:import', ['--batch' => 'domain-e', '--step' => $step])->assertSuccessful();
        }

        $items = Item::where('code', 'like', 'E-0_-001')->with('translations', 'fairnessReviews', 'versions')->orderBy('code')->get();
        $this->assertSame(array_keys(self::FP), $items->pluck('code')->all());
        foreach ($items as $item) {
            $this->assertSame([self::TEXT[$item->code], self::HASH[$item->code]], [$item->textSha256(), $item->content_hash]);
            $this->assertSame(self::FP[$item->code], $item->versions->first()->snapshot['full_record']['approved_fingerprint'] ?? null);
            $this->assertSame('draft', $item->status->value);
            $this->assertSame('pending', $item->ip_clearance instanceof \BackedEnum ? $item->ip_clearance->value : $item->ip_clearance);
            $this->assertCount(4, $item->currentTranslations()->reject(fn ($t) => $t->locale === 'en-US')->filter(fn ($t) => $t->language_status->value === 'approved'));
        }
        $this->assertSame(['E-01-001' => ['D', 'A'], 'E-02-001' => ['B', 'D'], 'E-03-001' => ['A', 'B'], 'E-04-001' => ['C', 'A']],
            $items->mapWithKeys(fn ($i) => [$i->code => [$i->key, $i->target_misconception]])->all());
        $this->assertSame(4, FairnessReview::whereIn('item_id', $items->pluck('id'))->where('decision', 'approve')->count());
    }

    public function test_steps_3_and_5_check_the_authorized_values_before_writing(): void
    {
        $this->seedTaxonomy();
        $this->artisan('pilot:import', ['--batch' => 'domain-e', '--step' => 2])->assertSuccessful();

        // Step 3: one language text other than the authorized one stops the step.
        $this->artisan('pilot:import', ['--batch' => 'domain-e', '--step' => 3, '--dry-run' => true])
            ->expectsOutputToContain('E-01-001|pt-BR|v1: approved, Americo Silva, text_sha256 2a8e507fa961ac5bd3216bcb9ebbd618764048d0110242299bc61a760ec35376')->assertSuccessful();
        $expected = [];
        foreach ($this->pilotStep(3, 'domain-e')['languages'] as $r) {
            $o = $r['options'];
            $expected["{$r['item_code']}|{$r['locale']}|v{$r['version']}"] = ['text_sha256' => hash('sha256', implode("\n", ['', '', '', '', '', $o['A']['rationale'], $o['B']['rationale'], $o['C']['rationale'], $o['D']['rationale']]))];
        }
        $wrong = $expected;
        $wrong['E-04-001|ru-UA|v1']['text_sha256'] = str_repeat('0', 64);
        $this->authorizeStep('domain-e', 3, ['authorized_by' => 'Americo Silva, MS, BCBA, IBA', 'authorized_on' => '2026-12-31', 'reference' => 'Test', 'expected' => $wrong]);
        $this->artisan('pilot:import', ['--batch' => 'domain-e', '--step' => 3])->expectsOutputToContain('E-04-001|ru-UA|v1: text_sha256 would be')->assertFailed();
        $this->assertSame(0, ItemTranslation::whereIn('item_id', Item::where('code', 'like', 'E-0_-001')->pluck('id'))->where('locale', '!=', 'en-US')->count());
        $this->authorizeStep('domain-e', 3, ['authorized_by' => 'Americo Silva, MS, BCBA, IBA', 'authorized_on' => '2026-12-31', 'reference' => 'Test', 'expected' => $expected]);
        $this->artisan('pilot:import', ['--batch' => 'domain-e', '--step' => 3])->expectsOutputToContain('every value equals the authorized values (16 records)')->assertSuccessful();

        // Step 5: each decision must be the authorized one, on the authorized master.
        $tied = [];
        foreach (self::HASH as $code => $hash) {
            $tied["{$code}|round 1"] = ['decision' => 'approve', 'content_hash' => $hash];
        }
        $wrong = $tied;
        $wrong['E-02-001|round 1']['content_hash'] = '4e8d62f3845609e7632b9aa77b3237e972d8e9f19d4ca4fe6733a6a049f19d9f';
        $this->authorizeStep('domain-e', 5, ['authorized_by' => 'Americo Silva, MS, BCBA, IBA', 'authorized_on' => '2026-12-31', 'reference' => 'Test', 'expected' => $wrong]);
        $this->artisan('pilot:import', ['--batch' => 'domain-e', '--step' => 5])->expectsOutputToContain('E-02-001|round 1: content_hash would be 1400525947844a4b')->assertFailed();
        $this->assertSame(0, FairnessReview::whereIn('item_id', Item::where('code', 'like', 'E-0_-001')->pluck('id'))->count());
        $this->authorizeStep('domain-e', 5, ['authorized_by' => 'Americo Silva, MS, BCBA, IBA', 'authorized_on' => '2026-12-31', 'reference' => 'Test', 'expected' => $tied]);
        $this->artisan('pilot:import', ['--batch' => 'domain-e', '--step' => 5])->expectsOutputToContain('every value equals the authorized values (4 decisions)')->assertSuccessful();
        $this->assertSame(4, FairnessReview::whereIn('item_id', Item::where('code', 'like', 'E-0_-001')->pluck('id'))->count());

        // Repeating the authorized step is accepted and records nothing more.
        $this->artisan('pilot:import', ['--batch' => 'domain-e', '--step' => 5])->expectsOutputToContain('every value equals the authorized values (4 decisions)')->assertSuccessful();
        $this->assertSame(4, FairnessReview::whereIn('item_id', Item::where('code', 'like', 'E-0_-001')->pluck('id'))->count());
    }
}
