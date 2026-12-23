<?php

namespace Tests\Feature;

use App\Models\Item;
use Tests\TestCase;

/** Domain E, batch 1: the import stops while the signed full_record_v1 fingerprints are not reproduced. */
class DomainEImportTest extends TestCase
{
    public function test_the_dry_run_stops_on_the_fingerprints_and_writes_nothing(): void
    {
        $this->seedBank();
        $this->assertSame(0, Item::where('code', 'like', 'E-0_-001')->count());

        $run = $this->artisan('pilot:import', ['--batch' => 'domain-e', '--step' => 2, '--dry-run' => true])->expectsOutputToContain('Import rejected. Nothing was written.');
        foreach (['E-01-001' => 'a389ec2898d32f6ef02d3263de7e76f47b947e8eba4bbe533b7c2d04d5c05b63', 'E-02-001' => 'cb7d5bca64b68e97ff1b05be219b966a98925f8a955580b417b8832b1787e4ce',
            'E-03-001' => 'f022e14aca97a26e7c984f9a82ff95b2abe34541c46cb00d499205f841343264', 'E-04-001' => '68ffccdb21d7e00e59e35e1441d8f13386fa30f65757ad2d7b43c2c4e94169d4'] as $code => $fp) {
            $run->expectsOutputToContain("is not the approved fingerprint {$fp}"); // one line per item: "{$code}: computed full_record_v1 … is not …"
        }
        $run->assertFailed();
        $this->assertSame(0, Item::where('code', 'like', 'E-0_-001')->count());
    }

    public function test_the_masters_match_their_signed_text_sha256_and_never_set_review_fields(): void
    {
        $file = $this->pilotStep(2, 'domain-e');
        $expected = ['E-01-001' => 'df85afb65d6884ae2de6bbfcad52bc2732f6ba9ad04d1dcc7d39c8dbd605b694', 'E-02-001' => 'c429141f180eb8baf36010a16da210bf26edb91a313bac6c4b1c51596d2fe09c',
            'E-03-001' => '83a4236cf214ee3d9d38ea78795c0dddc4b52cc96014f3e7efa5d31a42e7349c', 'E-04-001' => '56b495829d34335ed57e99d47891e268319841cd63774b8507b2c0620fac330f'];
        foreach ($file['masters'] as $m) {
            $o = $m['options'];
            $text = implode("\n", [$m['stem'], ...array_map(fn ($l) => $o[$l]['text'], ['A', 'B', 'C', 'D']), ...array_map(fn ($l) => $o[$l]['rationale'], ['A', 'B', 'C', 'D'])]);
            $this->assertSame($expected[$m['item_code']], hash('sha256', $text));
            $this->assertSame('draft', $m['status']);
            foreach (['ip_clearance', 'bcba_reviewer', 'released_at', 'fairness'] as $field) {
                $this->assertArrayNotHasKey($field, $m);
            }
        }
        $this->assertCount(16, $this->pilotStep(3, 'domain-e')['languages']);
        $this->assertCount(4, $this->pilotStep(5, 'domain-e')['fairness']['rounds'][0]['decisions']);
    }
}
