<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\BcbaApproval;
use App\Models\Item;
use App\Models\User;
use Tests\TestCase;

/**
 * A fictitious item (D-05-902, made only in the test database) goes through the
 * BCBA approval flow: dry run, real run refused without the written authorization
 * of the dry run, real run with it, the screen, a re-run, and a deviation note.
 */
class BcbaApprovalFlowFictitiousTest extends TestCase
{
    private const CODE = 'D-05-902';

    private const DECIDED_BY = 'Americo Silva, MS, BCBA, IBA';

    private const FORM = 'Fictitious signed approval form (test only)';

    private function fictitiousItem(): Item
    {
        $this->seedTaxonomy();
        $masters = $this->pilotStep(2, 'domain-d');
        $master = collect($masters['masters'])->firstWhere('item_code', 'D-05-001');
        $master['item_code'] = self::CODE;
        $master['stem'] = 'FICTITIOUS TEST ITEM. '.$master['stem'];
        $master['language_notes'] = 'Fictitious test item, not a real record';
        unset($master['full_record']);
        $this->importFile(['masters' => [$master], 'languages' => []] + $masters);

        return Item::where('code', self::CODE)->with('translations')->sole();
    }

    /** A batch with one approval row, served from a temporary folder. */
    private function batch(Item $item, ?string $textSha256 = null): void
    {
        $dir = sys_get_temp_dir().'/fictitious-bcba-'.uniqid();
        mkdir($dir);
        file_put_contents("{$dir}/step-1.json", json_encode([
            'source' => 'Fictitious approval file (test only)', 'batch' => 'fictitious-bcba', 'phase' => 1, 'step' => 1,
            'contains' => 'One fictitious BCBA approval (test only)',
            'bcba_approvals' => ['approvals' => [[
                'item_code' => self::CODE, 'english_version' => 'v1', 'text_sha256' => $textSha256 ?? $item->textSha256(),
                'full_record_v1' => null, 'reference' => self::FORM, 'signed_on' => '2026-12-22', 'decided_by' => self::DECIDED_BY,
            ]]],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        config(['examprep.pilot.batches.fictitious-bcba' => ['label' => 'Fictitious BCBA approvals (test only)', 'path' => $dir, 'domain' => 'D', 'steps' => [1]]]);
    }

    public function test_the_bcba_approval_flow_on_a_fictitious_item(): void
    {
        $item = $this->fictitiousItem();
        $romulo = User::factory()->role(StaffRole::Admin)->create(['name' => 'Rômulo Oliveira', 'email' => 'romulo@example.com']);
        $run = ['--batch' => 'fictitious-bcba', '--step' => 1, '--by' => 'romulo@example.com'];
        $log = [];

        // A row whose text_sha256 is not the staging text is refused.
        $this->batch($item, str_repeat('0', 64));
        $this->artisan('pilot:import', $run + ['--dry-run' => true])->expectsOutputToContain('Import rejected')->assertFailed();
        $log[] = 'wrong text_sha256: rejected, nothing written';

        // 1. Dry run: says what it would record, writes nothing.
        $this->batch($item);
        $this->artisan('pilot:import', $run + ['--dry-run' => true])
            ->expectsTable(['BCBA approvals', 'Count'], [['To record', 1], ['Already recorded', 0]])
            ->expectsOutputToContain('Dry run: nothing was written.')
            ->expectsOutputToContain('The real run needs the written authorization')->assertSuccessful();
        $this->assertSame(0, BcbaApproval::count());
        $this->assertNull($item->fresh()->bcbaApproval());
        $log[] = 'dry run: To record 1, nothing written';

        // 2. Real run without the written authorization of the dry run: refused.
        $this->artisan('pilot:import', $run)->expectsOutputToContain('Not written')->assertFailed();
        $this->assertSame(0, BcbaApproval::count());
        $log[] = 'real run without write_authorization: refused, nothing written';

        // 3. Real run with it.
        $this->authorizeStep('fictitious-bcba', 1, ['authorized_by' => self::DECIDED_BY, 'authorized_on' => '2026-12-22', 'reference' => 'Fictitious authorization (test only)']);
        $this->artisan('pilot:import', $run)
            ->expectsTable(['BCBA approvals', 'Count'], [['Recorded now', 1], ['Already recorded', 0]])
            ->expectsOutputToContain('real run authorized by '.self::DECIDED_BY.', 2026-12-22')->assertSuccessful();
        $a = BcbaApproval::sole();
        $this->assertSame([self::DECIDED_BY, 'Rômulo Oliveira', $romulo->id], [$a->decided_by, $a->recorded_by_name, $a->recorded_by]);
        $this->assertStringContainsString('real run authorized by '.self::DECIDED_BY, $a->recorded_from);
        $log[] = 'real run with write_authorization: recorded';

        // 4. The screen.
        $shown = Item::where('code', self::CODE)->with('translations')->sole()->bcbaApproval();
        $this->assertSame([true, self::DECIDED_BY, 'Rômulo Oliveira', self::FORM], [$shown['explicit'], $shown['decided_by'], $shown['recorded_by'], $shown['record']]);

        // 5. Running it again records nothing.
        $this->artisan('pilot:import', $run)->expectsTable(['BCBA approvals', 'Count'], [['Recorded now', 0], ['Already recorded', 1]])->assertSuccessful();
        $this->assertSame(1, BcbaApproval::count());
        $log[] = 're-run: Already recorded 1, nothing written';

        // 6. A deviation note next to the record; the record stays as written.
        $note = 'Deviation (test only): recorded before the dry run was authorized in writing; accepted on a fictitious reconciliation.';
        $this->artisan('records:recorded-by', ['kind' => 'bcba-approval', 'refs' => [(string) $a->id], '--recorded-by' => 'Rômulo Oliveira', '--note' => $note, '--by' => 'romulo@example.com'])
            ->expectsOutputToContain('Recorder note added to 1 record(s).')->assertSuccessful();
        $shown = Item::where('code', self::CODE)->with('translations')->sole()->bcbaApproval();
        $this->assertStringStartsWith($note.' (note by Rômulo Oliveira, ', $shown['notes'][0]);
        $this->assertSame($a->getAttributes(), BcbaApproval::sole()->getAttributes());
        $this->actingAs($romulo)->get(route('staff.items.show', Item::where('code', self::CODE)->sole()))->assertOk()
            ->assertSee('decided by '.self::DECIDED_BY.'; recorded by Rômulo Oliveira', false)->assertSee('Note on the record: '.$note, false);
        $log[] = 'deviation note added; record unchanged';

        fwrite(STDERR, "\n=== Fictitious item ".self::CODE." (test database only): BCBA approval flow ===\n"
            .implode("\n", array_map(fn ($l, $n) => ($n + 1).'. '.$l, $log, array_keys($log)))."\n"
            ."id | item | version | reference | signed_on | decided_by | recorded_by (user id) | recorded_by_name\n"
            .sprintf("%d | %s | %s | %s | %s | %s | %d (%s) | %s\n", $a->id, self::CODE, $a->english_version, $a->reference, $a->signed_on->toDateString(),
                $a->decided_by, $a->recorded_by, $romulo->email, $a->recorded_by_name)
            .'screen: approved ('.$shown['reference'].'); decided by '.$shown['decided_by'].'; recorded by '.$shown['recorded_by']."\n"
            .'note on the record: '.$shown['notes'][0]."\n");

        // Records are never changed afterwards.
        $this->expectException(\Throwable::class);
        $a->update(['decided_by' => 'Someone Else']);
    }
}
