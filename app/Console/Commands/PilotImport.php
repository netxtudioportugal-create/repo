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

        // Steps that record BCBA decisions or correct masters are written only after someone
        // checked their dry run and authorized the real run in writing (write_authorization
        // in the file). Without it the step runs as a dry run, and is refused if it would write.
        $this->dry = (bool) $this->option('dry-run');
        $guarded = isset($file['bcba_approvals']) || isset($file['master_source_corrections']) || ! empty($batch['requires_write_authorization']);
        $authorized = $guarded ? $this->writeAuthorization($file) : null;
        $forced = $guarded && ! $this->dry && ! $authorized;
        if ($forced) {
            $this->dry = true;
        }
        if ($authorized) {
            $file['source'] .= "; dry run checked and real run authorized by {$authorized}";
        }
        $this->writes = 0;

        try {
            match (true) {
                isset($file['terminology']) => $this->terminology($terminology, $file['terminology']),
                isset($file['fairness']) => $this->fairness(app(FairnessDecisions::class), $file['fairness'], "{$file['source']} (batch {$name}, step {$step})", $authorized ? ($file['write_authorization']['expected'] ?? null) : null),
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

        if ($forced && $this->writes > 0) {
            $this->error('Not written: this step needs the written authorization of its dry run (write_authorization in the file: authorized_by, authorized_on, reference). Nothing was written.');

            return self::FAILURE;
        }
        if ($this->dry) {
            $this->warn($forced ? 'Nothing to write: everything in this step is already recorded.' : 'Dry run: nothing was written.');
            if ($guarded && ! $forced && ! $authorized) {
                $this->warn('The real run needs the written authorization of this dry run in the file (write_authorization: authorized_by, authorized_on, reference).');
            }

            return self::SUCCESS;
        }
        if ($authorized) {
            $this->line("  real run authorized by {$authorized}");
        }

        return $this->call('pilot:evidence', ['--batch' => $name]
            + (isset($file['corrections']) || isset($file['languages']) ? ['--records' => true] : [])
            + (isset($file['master_source_corrections']) ? ['--records' => true] : [])
            + (isset($file['bcba_approvals']) ? ['--english' => true] : [])
            + (isset($file['source_revisions']) || isset($file['lock_notes']) || isset($file['master_source_corrections']) || ! empty($file['masters']) ? ['--english' => true] : []));
    }

    private bool $dry = false;

    private int $writes = 0;

    /** "<name>, <date> (<reference>)" when the file carries a complete written authorization of its dry run. */
    private function writeAuthorization(array $file): ?string
    {
        $a = $file['write_authorization'] ?? null;
        if (! is_array($a) || empty($a['authorized_on']) || empty($a['reference']) || ! User::isPersonalName((string) ($a['authorized_by'] ?? ''))
            || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $a['authorized_on'])) {
            return null;
        }

        return "{$a['authorized_by']}, {$a['authorized_on']} ({$a['reference']})";
    }

    private function terminology(TerminologyImporter $importer, array $packages): void
    {
        $report = $importer->import($packages, $this->dry);

        $byLocale = fn (array $ids) => collect($ids)->countBy(fn ($id) => explode('|', $id)[1]);
        $created = $byLocale($report['created']);
        $unchanged = $byLocale($report['unchanged']);

        $this->table(['Terminology', 'Created', 'Unchanged'], $created->keys()->merge($unchanged->keys())->unique()->sort()->map(
            fn ($l) => [$l, $created[$l] ?? 0, $unchanged[$l] ?? 0],
        )->values()->all());
    }

    private function fairness(FairnessDecisions $service, array $data, string $source, ?array $expected = null): void
    {
        // An authorization may name the exact decisions and the master each one is tied to.
        if (is_array($expected)) {
            $check = $service->record($data, true, $source);
            $problems = [];
            foreach (array_unique([...array_keys($expected), ...array_keys($check['tied'])]) as $id) {
                $want = $expected[$id] ?? null;
                $got = $check['tied'][$id] ?? null;
                foreach (['decision', 'content_hash'] as $field) {
                    if (! $want || ! $got || (string) ($want[$field] ?? '') !== (string) ($got[$field] ?? '')) {
                        $problems["authorized.{$id}"][] = "{$id}: {$field} would be ".($got[$field] ?? 'nothing').', the authorization allows '.($want[$field] ?? 'nothing').'.';
                    }
                }
            }
            if ($problems) {
                throw ValidationException::withMessages($problems);
            }
            $this->line('  every value equals the authorized values ('.count($expected).' decisions)');
        }

        $report = $service->record($data, $this->dry, $source);
        $this->writes = count($report['recorded']) + count($report['completed']);

        $this->table(['Fairness decisions', 'Count'], [
            [$this->dry ? 'To record' : 'Recorded now', count($report['recorded'])],
            ['Checks added to a decision-only entry', count($report['completed'])],
            ['Already recorded', count($report['unchanged'])],
        ]);
        foreach ($report['tied'] as $id => $t) {
            $this->line("  {$id}: {$t['decision']}, tied to content_hash ".($t['content_hash'] ?? '(history round, no master)'));
        }
        $this->table(['Item', 'Last decision'], collect($report['final'])->map(fn ($d, $code) => [$code, $d])->values()->all());
        $this->line($report['untouched'] ? '  unchanged: items and language records (status, BCBA, release and language fields)' : '  CHANGED: items or language records');
    }

    private function bcbaApprovals(BcbaApprovals $service, array $data, string $source): void
    {
        $recorder = User::where('email', (string) $this->option('by'))->first();
        $report = $service->record($data, $this->dry, $source, $recorder);

        $this->writes = count($report['recorded']);
        $this->table(['BCBA approvals', 'Count'], [[$this->dry ? 'To record' : 'Recorded now', count($report['recorded'])], ['Already recorded', count($report['unchanged'])]]);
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

        $report = $service->apply($data, $this->dry, $source, $recorder);
        $this->writes = count($report['items']);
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
        $report = $service->apply($data, $this->dry, $source);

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
        $report = $service->apply($data, $this->dry);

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
        $report = $service->apply($data, $this->dry, source: $source);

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
        // An authorization may name the exact values the import may produce (the authorized
        // dry run). They are checked on a dry run first; any difference and nothing is written.
        $expected = $file['write_authorization']['expected'] ?? null;
        if (is_array($expected)) {
            $check = $importer->import($file, true);
            $problems = [];
            $produced = $check['hashes'] + $check['language_hashes'];
            foreach (array_unique([...array_keys($expected), ...array_keys($produced)]) as $code) {
                $want = $expected[$code] ?? null;
                $got = $produced[$code] ?? null;
                foreach (str_contains((string) $code, '|') ? ['text_sha256'] : ['full_record_v1', 'content_hash'] as $field) {
                    if (! $want || ! $got || ! hash_equals((string) ($want[$field] ?? ''), (string) ($got[$field] ?? ''))) {
                        $problems["authorized.{$code}"][] = "{$code}: {$field} would be ".($got[$field] ?? 'nothing').', the authorization allows '.($want[$field] ?? 'nothing').'.';
                    }
                }
            }
            if ($problems) {
                throw ValidationException::withMessages($problems);
            }
            $this->line('  every value equals the authorized values ('.count($expected).' records)');
        }

        $report = $importer->import($file, $this->dry);

        $this->table(['', 'Created', 'Updated', 'Unchanged', 'Skipped'], [
            ['Masters', ...array_map('count', array_values($report['masters']))],
            ['Language records', ...array_map('count', array_values($report['languages']))],
        ]);
        $this->writes = count($report['masters']['created']) + count($report['masters']['updated']) + count($report['languages']['created']) + count($report['languages']['updated']);
        foreach ($report['hashes'] as $code => $h) {
            $this->line("  {$code}: key {$h['key']}, target misconception ".($h['target_misconception'] ?? 'none')
                .($h['full_record_v1'] ? ", full_record_v1 {$h['full_record_v1']} (equals the approved fingerprint)" : '')
                .", content_hash {$h['content_hash']}");
        }
        foreach ($report['language_hashes'] as $id => $h) {
            $this->line("  {$id}: {$h['status']}, {$h['reviewer']}, text_sha256 {$h['text_sha256']}");
        }
        foreach ([...$report['masters']['skipped'], ...$report['languages']['skipped']] as $skipped) {
            $this->line("  skipped: {$skipped}");
        }

        $this->line(count($report['stale']).' language record(s) turned stale'.($report['stale'] ? ':' : '.'));
        foreach ($report['stale'] as $id) {
            $this->line("  {$id}");
        }
    }
}
