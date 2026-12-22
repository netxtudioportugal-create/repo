<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\BcbaApprovals;
use App\Services\EnglishLockNotes;
use App\Services\FairnessDecisions;
use App\Services\ItemImporter;
use App\Services\LanguageCorrections;
use App\Services\MasterSourceCorrections;
use App\Services\SourceRevisions;
use App\Services\TerminologyImporter;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class PilotImport extends Command
{
    protected $signature = 'pilot:import
        {--batch= : Content batch: ethics (default) or domain-b}
        {--step= : Step of that batch to run}
        {--dry-run : Validate and report without writing}
        {--by= : Email of the admin account running the step (needed where a step records carry-overs; the account must carry a full name)}';

    protected $description = 'Run one import step of a content batch in one transaction, then print the evidence. Run the steps in order, one at a time.';

    public function handle(ItemImporter $items, TerminologyImporter $terminology, LanguageCorrections $corrections): int
    {
        $name = $this->option('batch') ?: config('examprep.pilot.default');
        $batch = config("examprep.pilot.batches.{$name}");
        if (! $batch) {
            $this->error("Unknown batch {$name}. Batches: ".implode(', ', array_keys(config('examprep.pilot.batches'))).'.');

            return self::FAILURE;
        }

        $step = (int) $this->option('step');
        if (! in_array($step, $batch['steps'], true)) {
            $this->error("Choose a step of {$batch['label']} with --step=".implode(', ', $batch['steps']).'.');

            return self::FAILURE;
        }

        $file = json_decode(file_get_contents("{$batch['path']}/step-{$step}.json"), true, flags: JSON_THROW_ON_ERROR);
        $this->info("{$batch['label']}. Phase {$file['phase']}, step {$step}: {$file['contains']}");

        try {
            match (true) {
                isset($file['terminology']) => $this->terminology($terminology, $file['terminology']),
                isset($file['fairness']) => $this->fairness(app(FairnessDecisions::class), $file['fairness'], "{$file['source']} (batch {$name}, step {$step})"),
                isset($file['bcba_approvals']) => $this->bcbaApprovals(app(BcbaApprovals::class), $file['bcba_approvals'], "{$file['source']} (batch {$name}, step {$step})"),
                isset($file['master_source_corrections']) => $this->masterSourceCorrections(app(MasterSourceCorrections::class), $file['master_source_corrections'], "{$file['source']} (batch {$name}, step {$step})"),
                isset($file['source_revisions']) => $this->sourceRevisions(app(SourceRevisions::class), $file['source_revisions'], "{$file['source']} (batch {$name}, step {$step})"),
                isset($file['lock_notes']) => $this->lockNotes(app(EnglishLockNotes::class), $file['lock_notes']),
                isset($file['corrections']) => $this->corrections($corrections, $file['corrections'], "{$file['source']} (batch {$name}, step {$step})"),
                default => $this->items($items, $file),
            };
        } catch (ValidationException $e) {
            $this->error('Import rejected. Nothing was written.');
            foreach ($e->errors() as $field => $messages) {
                $this->line("  {$field}: ".implode(' ', $messages));
            }

            return self::FAILURE;
        }

        if ($this->option('dry-run')) {
            $this->warn('Dry run: nothing was written.');

            return self::SUCCESS;
        }

        return $this->call('pilot:evidence', ['--batch' => $name]
            + (isset($file['corrections']) || isset($file['languages']) ? ['--records' => true] : [])
            + (isset($file['master_source_corrections']) ? ['--records' => true] : [])
            + (isset($file['bcba_approvals']) ? ['--english' => true] : [])
            + (isset($file['source_revisions']) || isset($file['lock_notes']) || isset($file['master_source_corrections']) || ! empty($file['masters']) ? ['--english' => true] : []));
    }

    private function terminology(TerminologyImporter $importer, array $packages): void
    {
        $report = $importer->import($packages, (bool) $this->option('dry-run'));

        $byLocale = fn (array $ids) => collect($ids)->countBy(fn ($id) => explode('|', $id)[1]);
        $created = $byLocale($report['created']);
        $unchanged = $byLocale($report['unchanged']);

        $this->table(['Terminology', 'Created', 'Unchanged'], $created->keys()->merge($unchanged->keys())->unique()->sort()->map(
            fn ($l) => [$l, $created[$l] ?? 0, $unchanged[$l] ?? 0],
        )->values()->all());
    }

    private function fairness(FairnessDecisions $service, array $data, string $source): void
    {
        $report = $service->record($data, (bool) $this->option('dry-run'), $source);

        $this->table(['Fairness decisions', 'Count'], [
            ['Recorded now', count($report['recorded'])],
            ['Checks added to a decision-only entry', count($report['completed'])],
            ['Already recorded', count($report['unchanged'])],
        ]);
        $this->table(['Item', 'Last decision'], collect($report['final'])->map(fn ($d, $code) => [$code, $d])->values()->all());
        $this->line($report['untouched'] ? '  unchanged: items and language records (status, BCBA, release and language fields)' : '  CHANGED: items or language records');
    }

    private function bcbaApprovals(BcbaApprovals $service, array $data, string $source): void
    {
        $recorder = User::where('email', (string) $this->option('by'))->first();
        $report = $service->record($data, (bool) $this->option('dry-run'), $source, $recorder);

        $this->table(['BCBA approvals', 'Count'], [['Recorded now', count($report['recorded'])], ['Already recorded', count($report['unchanged'])]]);
        foreach ($report['recorded'] as $line) {
            $this->line("  {$line}");
        }
        $this->line($report['untouched'] ? '  unchanged: items, text, language records, fairness and IP' : '  CHANGED: items or decisions');
    }

    private function masterSourceCorrections(MasterSourceCorrections $service, array $data, string $source): void
    {
        // Carry-overs are recorded under the admin who runs the step, by their real name.
        $recorder = User::where('email', (string) $this->option('by'))->first();
        $carries = collect($data['corrections'] ?? [])->contains(fn ($r) => ($r['carry_over']['fairness'] ?? false) || ($r['carry_over']['translations'] ?? false));
        if ($carries && ! $recorder) {
            throw ValidationException::withMessages(['by' => 'This step records carry-overs: give your admin account with --by=<email>; it must carry your full name.']);
        }

        $report = $service->apply($data, (bool) $this->option('dry-run'), $source, $recorder);
        if ($recorder) {
            $this->line("  carry-overs recorded by {$recorder->name} ({$recorder->email})");
        }

        foreach ($report['items'] as $line) {
            $this->info("{$line['item']}: master_version {$line['master_version']}, content revision {$line['content_revision']}, content_hash {$line['content_hash']}");
            if (! empty($line['pending'])) {
                $this->warn('  BCBA decision pending in the file: dry run only.');
            }
            $this->line('  content_hash before '.$line['content_hash_full']['old']);
            $this->line('  content_hash after  '.$line['content_hash_full']['new']);
            $this->line('  text_sha256 before  '.$line['text_sha256']);
            $this->line('  text_sha256 after   '.$line['text_sha256_after'].($line['text_sha256_after'] === $line['text_sha256'] ? ' (unchanged)' : ' CHANGED'));
            $this->table(['Field', 'Now', 'After'], collect($line['fields'] + ['lock note' => $line['lock_note']])
                ->map(fn ($f, $k) => [$k, $f['old'] ?? '(blank)', $f['new']])->values()->all());
            $this->line('  fairness: '.($line['fairness'] ?? 'not carried over'));
            foreach ($line['translations'] ?? ['none carried over'] as $t) {
                $this->line("  language record: {$t}");
            }
        }
        foreach ($report['unchanged'] as $code) {
            $this->line("  {$code}: already applied, nothing to do");
        }
        foreach ($report['earlier_carry_overs'] as $code => $n) {
            $this->warn("  {$code}: {$n} carry-over(s) recorded earlier without the form reference or recorder; left as written");
        }
        foreach ($report['lock_notes'] as $n) {
            $this->info("{$n['item']}: already applied; English lock note replaced (no new version)");
            $this->line("  was: {$n['old']}");
            $this->line("  now: {$n['new']}");
        }
        foreach ($report['untouched'] as $what => $same) {
            $this->line(($same ? '  unchanged: ' : '  CHANGED: ').$what);
        }
        $this->line('  no IP decision written');
    }

    private function sourceRevisions(SourceRevisions $service, array $data, string $source): void
    {
        $report = $service->apply($data, (bool) $this->option('dry-run'), $source);

        $this->table(['Source record revisions', 'Count'], [
            ['Recorded now', count($report['recorded'])],
            ['Already recorded', count($report['unchanged'])],
        ]);
        foreach ($report['recorded'] as $id) {
            $this->line("  revised: {$id}");
        }
        foreach ($report['untouched'] as $what => $same) {
            $this->line(($same ? '  unchanged: ' : '  CHANGED: ').$what);
        }
    }

    private function lockNotes(EnglishLockNotes $service, array $data): void
    {
        $report = $service->apply($data, (bool) $this->option('dry-run'));

        $this->table(['English lock notes', 'Count'], [
            ['Written now', count($report['written'])],
            ['Already there', count($report['unchanged'])],
            ['Not added (stopped)', count($report['held'])],
        ]);
        foreach ($report['held'] as $code => $reason) {
            $this->warn("  not added, {$code}: {$reason}");
        }
        foreach ($report['untouched'] as $what => $same) {
            $this->line(($same ? '  unchanged: ' : '  CHANGED: ').$what);
        }
    }

    private function corrections(LanguageCorrections $service, array $data, string $source): void
    {
        $report = $service->apply($data, (bool) $this->option('dry-run'), source: $source);

        $this->table(['', 'Done', 'Already applied', 'Kept (set by a reviewer)'], [
            ['New versions (text changes)', count($report['versions']['created']), count($report['versions']['unchanged']), '-'],
            ['Language status', count($report['statuses']['updated']), count($report['statuses']['unchanged']), count($report['statuses']['kept_reviewer_decision'])],
        ]);
        foreach ($report['versions']['created'] as $id) {
            $this->line("  new version: {$id}");
        }
        foreach ($report['statuses']['kept_reviewer_decision'] as $id) {
            $this->warn("  not changed, decided by a language reviewer: {$id}");
        }
        foreach ($report['untouched'] as $what => $same) {
            $this->line(($same ? '  unchanged: ' : '  CHANGED: ').$what);
        }
    }

    private function items(ItemImporter $importer, array $file): void
    {
        $report = $importer->import($file, (bool) $this->option('dry-run'));

        $this->table(['', 'Created', 'Updated', 'Unchanged', 'Skipped'], [
            ['Masters', ...array_map('count', array_values($report['masters']))],
            ['Language records', ...array_map('count', array_values($report['languages']))],
        ]);
        foreach ([...$report['masters']['skipped'], ...$report['languages']['skipped']] as $skipped) {
            $this->line("  skipped: {$skipped}");
        }

        $this->line(count($report['stale']).' language record(s) turned stale'.($report['stale'] ? ':' : '.'));
        foreach ($report['stale'] as $id) {
            $this->line("  {$id}");
        }
    }
}
