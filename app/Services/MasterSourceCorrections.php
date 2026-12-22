<?php

namespace App\Services;

use App\Enums\ItemStatus;
use App\Enums\LanguageStatus;
use App\Models\DecisionCarryOver;
use App\Models\Item;
use App\Models\ItemSourceRevision;
use App\Models\ItemStatusChange;
use App\Models\ItemVersion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Corrections of an English master's cited standards and source record, signed
 * by the BCBA, with the candidate text unchanged (stem, options, key and
 * explanations).
 *
 * - The file names master_version before and after and the full text_sha256 of
 *   the current text. If either differs from staging, nothing is written.
 * - source_standard is part of content_hash, so the master gets the new
 *   master_version, a new content revision and a new content_hash; the text
 *   hash does not change. The status stays as it is; no IP decision is written.
 * - On the BCBA decision named in the file, the fairness decision on the old
 *   master and the approved language records are kept for the new master and
 *   recorded as carried over (decision_carry_overs: which decision, from which
 *   master to which, text hash, who decided and when). They are not new
 *   decisions. Language records are carried only if no explanation cites a
 *   standard; they do not turn stale.
 * - All or nothing; a dry run reports everything and writes nothing.
 */
class MasterSourceCorrections
{
    private const FIELDS = ['source_standard' => 'source_ref', 'authority_source' => 'authority_source', 'authority_version' => 'authority_version', 'source_checked_on' => 'source_checked_on'];

    public function __construct(private ItemImporter $importer) {}

    /**
     * $recorder is the admin who runs the import; each carry-over keeps that
     * account and its name as written then. It must be a person's name.
     */
    public function apply(array $data, bool $dryRun = false, ?string $source = null, ?User $recorder = null): array
    {
        $rows = $this->rows($data);
        if ($recorder && (! $recorder->hasRole('admin') || $recorder->isReadOnly() || ! $recorder->hasPersonalName())) {
            throw ValidationException::withMessages(['by' => "Carry-overs are recorded under an admin account with a person's full name; {$recorder->email} is named \"{$recorder->name}\"."]);
        }
        $report = ['items' => [], 'unchanged' => [], 'lock_notes' => [], 'earlier_carry_overs' => [], 'untouched' => []];
        $errors = [];

        try {
            DB::transaction(function () use ($rows, $dryRun, $source, $recorder, &$report, &$errors) {
                $ids = Item::whereIn('code', array_column($rows, 'item_code'))->pluck('id')->all();
                $before = $this->fingerprints($ids);

                foreach ($rows as $row) {
                    $code = $row['item_code'];
                    $item = Item::where('code', $code)->with('domain', 'task', 'translations', 'fairnessReviews', 'ipClearances', 'carryOvers')->lockForUpdate()->first();
                    if (! $item) {
                        $errors[$code][] = 'Not in staging.';

                        continue;
                    }
                    $text = $item->textSha256();
                    $line = ['item' => $code, 'text_sha256' => $text];

                    // Re-run after it was applied: nothing to do, except a corrected lock note.
                    $english = $item->translations->firstWhere('locale', config('examprep.fallback_locale'));
                    if ($item->master_version === (int) $row['to_master_version']
                        && hash_equals($row['text_sha256'], (string) $text) && $item->source_ref === $row['fields']['source_standard']) {
                        // Carry-overs written before the reference and recorder were kept stay as written.
                        $earlier = $item->carryOvers->filter(fn (DecisionCarryOver $c) => $c->to_master_version === $item->master_version && (! $c->reference || ! $c->recorded_by_name));
                        if ($earlier->isNotEmpty()) {
                            $report['earlier_carry_overs'][$code] = $earlier->count();
                        }
                        if ($english?->language_notes === $row['lock_note']) {
                            $report['unchanged'][] = $code;

                            continue;
                        }
                        // The lock note is outside the hashes: replacing it makes no new version. Only the
                        // note this file names in replaces_lock_note is replaced, and the old text is logged.
                        if (! $english || ! in_array($english->language_notes, (array) ($row['replaces_lock_note'] ?? []), true)) {
                            $errors[$code][] = 'Already corrected, but the English lock note is "'.$english?->language_notes.'", not one this file replaces. Nothing was written.';

                            continue;
                        }
                        DB::table('item_translations')->where('id', $english->id)->update(['language_notes' => $row['lock_note'], 'updated_at' => now()]);
                        ItemStatusChange::create([
                            'item_id' => $item->id, 'item_version' => $item->version,
                            'from_status' => $item->status->value, 'to_status' => $item->status->value,
                            'note' => "English lock note now cites the signed file; no new version. Was: \"{$english->language_notes}\"",
                        ]);
                        $report['lock_notes'][] = ['item' => $code, 'old' => $english->language_notes, 'new' => $row['lock_note']];

                        continue;
                    }

                    // Nothing to correct: every field and the lock note already hold the new values
                    // (e.g. a staging that imported the corrected file). No new master.
                    $same = $english?->language_notes === $row['lock_note'] && $item->master_version === (int) $row['from_master_version'];
                    foreach (self::FIELDS as $field => $column) {
                        $value = $item->getAttribute($column);
                        $same = $same && ($value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value) === $row['fields'][$field];
                    }
                    if ($same) {
                        $report['unchanged'][] = $code;

                        continue;
                    }
                    // The BCBA decision not yet in the file: a dry run shows everything, a real run is refused.
                    if (! empty($row['approval_pending'])) {
                        if (! $dryRun) {
                            $errors[$code][] = 'The BCBA decision is still pending in the file (approval_pending): only a dry run is possible. Nothing was written.';

                            continue;
                        }
                        $row['approved_on'] ??= now()->toDateString(); // dry run only, rolled back
                        $line['pending'] = true;
                    }

                    if ($item->status === ItemStatus::Retired) {
                        $errors[$code][] = 'Retired item.';
                    }
                    if ($item->master_version !== (int) $row['from_master_version']) {
                        $errors[$code][] = "Staging has master_version {$item->master_version}, the file expects {$row['from_master_version']}. Nothing was written.";
                    }
                    if (! hash_equals($row['text_sha256'], (string) $text)) {
                        $errors[$code][] = "text_sha256 in staging is {$text}, the file expects {$row['text_sha256']}. Nothing was written.";
                    }
                    if (! hash_equals((string) $item->content_hash, $this->importer->recomputedHash($item))) {
                        $errors[$code][] = 'content_hash does not match the stored text; repair that first.';
                    }

                    $fairness = $item->currentFairnessReview();
                    if (($row['carry_over']['fairness'] ?? false) && ! $fairness) {
                        $errors[$code][] = 'The file keeps the fairness decision, but there is none on the current master.';
                    }
                    $translations = $item->currentTranslations()->reject(fn ($t) => $t->locale === config('examprep.fallback_locale'));
                    if ($row['carry_over']['translations'] ?? false) {
                        foreach ($translations as $t) {
                            if ($t->isStale() || $t->source_master_version !== $item->master_version) {
                                $errors[$code][] = "{$t->locale} v{$t->version} is not a live record of the current master; it cannot be carried over.";
                            }
                        }
                        // Explanations that cite a standard only matter when the cited standards
                        // change; the same numbers written another way leave them valid.
                        $numbers = fn (?string $s) => collect(preg_match_all('/\b[12]\.\d{2}\b/', (string) $s, $m) ? $m[0] : [])->unique()->sort()->values()->all();
                        $standardsChanged = $numbers($item->source_ref) !== $numbers($row['fields']['source_standard']);
                        $english = $item->translations->firstWhere('locale', config('examprep.fallback_locale'));
                        foreach ($standardsChanged ? [$english, ...$translations->values()->all()] : [] as $t) {
                            foreach ([$t->rationale, ...array_values($t->option_rationales ?? [])] as $r) {
                                if (preg_match('/\b[12]\.\d{2}\b/u', (string) $r)) {
                                    $errors[$code][] = "An explanation ({$t->locale}) cites a standard; its language records need review, they are not carried over.";
                                    break 2;
                                }
                            }
                        }
                    }
                    if (isset($errors[$code])) {
                        continue;
                    }

                    $old = ['master_version' => $item->master_version, 'version' => $item->version, 'content_hash' => $item->content_hash];
                    foreach (self::FIELDS as $field => $column) {
                        $value = $item->getAttribute($column);
                        $line['fields'][$field] = [
                            'old' => $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value,
                            'new' => $row['fields'][$field],
                        ];
                        $item->setAttribute($column, $row['fields'][$field]);
                    }
                    $item->master_version = (int) $row['to_master_version'];
                    $item->version = $old['version'] + 1;
                    $item->content_hash = $this->importer->recomputedHash($item);
                    $item->save();

                    $englishRow = $item->translations->firstWhere('locale', config('examprep.fallback_locale'));
                    $line['lock_note'] = ['old' => $englishRow->language_notes, 'new' => $row['lock_note']];
                    DB::table('item_translations')->where('id', $englishRow->id)
                        ->update(['language_notes' => $row['lock_note'], 'source_master_version' => $item->master_version, 'updated_at' => now()]);

                    ItemVersion::create(['item_id' => $item->id, 'version' => $item->version, 'content_hash' => $item->content_hash, 'snapshot' => [
                        'reason' => 'Cited standards and source record corrected; candidate text unchanged.',
                        'master_version' => $item->master_version, 'text_sha256' => $text,
                        'approved' => $row['approval'], 'approved_by' => $row['approved_by'], 'approved_on' => $row['approved_on'],
                    ] + array_map(fn ($f) => $f['new'], $line['fields'])]);
                    ItemStatusChange::create([
                        'item_id' => $item->id, 'item_version' => $item->version,
                        'from_status' => $item->status->value, 'to_status' => $item->status->value,
                        'note' => "Master v{$old['master_version']} → v{$item->master_version}: cited standards corrected ({$row['approval']}); candidate text unchanged",
                    ]);

                    // The source-record fields outside the hash also go to the dated source history.
                    foreach (['authority_source', 'authority_version', 'source_checked_on'] as $field) {
                        if ($line['fields'][$field]['old'] !== $line['fields'][$field]['new']) {
                            ItemSourceRevision::create([
                                'item_id' => $item->id, 'field' => $field,
                                'old_value' => $line['fields'][$field]['old'], 'new_value' => $line['fields'][$field]['new'],
                                'approved_in' => $row['approval'].' ('.$row['approved_by'].')', 'approved_on' => $row['approved_on'],
                                'master_version' => $item->master_version, 'item_version' => $item->version, 'content_hash' => $item->content_hash,
                                'recorded_from' => $source,
                            ]);
                        }
                    }

                    $carry = fn (string $kind, int $sourceId, array $from) => DecisionCarryOver::create([
                        'item_id' => $item->id, 'kind' => $kind, 'source_id' => $sourceId,
                        'from_master_version' => $from['master_version'], 'from_item_version' => $from['version'], 'from_content_hash' => $from['content_hash'],
                        'to_master_version' => $item->master_version, 'to_item_version' => $item->version, 'to_content_hash' => $item->content_hash,
                        'text_sha256' => $text, 'basis' => $row['carry_over']['basis'], 'decided_by' => $row['approved_by'], 'decided_on' => $row['approved_on'],
                        'reference' => $row['carry_over']['reference'], 'recorded_by' => $recorder?->id, 'recorded_by_name' => $recorder?->name,
                        'recorded_from' => $source,
                    ]);
                    if ($row['carry_over']['fairness'] ?? false) {
                        $carry('fairness', $fairness->id, $old);
                        $line['fairness'] = "{$fairness->decision} (round {$fairness->round}, {$fairness->reviewer}, {$fairness->reviewed_on->toDateString()}) kept for master v{$item->master_version}"
                            ."; {$row['carry_over']['reference']}; recorded by ".($recorder?->name ?? 'nobody named');
                    }
                    if ($row['carry_over']['translations'] ?? false) {
                        foreach ($translations as $t) {
                            $carry('translation', $t->id, $old);
                            DB::table('item_translations')->where('id', $t->id)->update(['source_master_version' => $item->master_version]);
                            $line['translations'][] = "{$t->locale} v{$t->version} ({$t->language_status->value}, {$t->language_reviewer}) kept for master v{$item->master_version}";
                        }
                    }

                    $line['master_version'] = "{$old['master_version']} → {$item->master_version}";
                    $line['content_revision'] = "{$old['version']} → {$item->version}";
                    $line['content_hash'] = substr($old['content_hash'], 0, 12).' → '.substr($item->content_hash, 0, 12);
                    $line['content_hash_full'] = ['old' => $old['content_hash'], 'new' => $item->content_hash];
                    $fresh = $item->fresh(['translations']);
                    $line['text_sha256_after'] = $fresh->textSha256();
                    if ($line['text_sha256_after'] !== $text) {
                        $errors[$code][] = 'The text hash changed. Nothing was written.';
                    }
                    $report['items'][] = $line;
                }

                $after = $this->fingerprints($ids);
                foreach ($before as $what => $value) {
                    $report['untouched'][$what] = $value === $after[$what];
                }
                if ($errors) {
                    throw ValidationException::withMessages($errors);
                }
                if (in_array(false, $report['untouched'], true)) {
                    throw new \RuntimeException('Something outside the correction changed. Nothing was written.');
                }
                if ($dryRun) {
                    throw new MasterSourceDryRun;
                }
            });
        } catch (MasterSourceDryRun) {
            // dry run: nothing written, report kept
        }

        return $report;
    }

    private function rows(array $data): array
    {
        $errors = [];
        foreach ($data['corrections'] ?? [] as $i => $row) {
            $where = "corrections.{$i}";
            if (empty($row['item_code']) || ! isset($row['from_master_version'], $row['to_master_version'])
                || (int) $row['to_master_version'] <= (int) $row['from_master_version']) {
                $errors[$where][] = 'Each row needs item_code and a to_master_version above from_master_version.';
            }
            if (! preg_match('/^[0-9a-f]{64}$/', (string) ($row['text_sha256'] ?? ''))) {
                $errors[$where][] = 'Give the full text_sha256 (64 hex) of the current text.';
            }
            if (array_keys($row['fields'] ?? []) !== array_keys(self::FIELDS)) {
                $errors[$where][] = 'fields must be exactly: '.implode(', ', array_keys(self::FIELDS)).'.';
            }
            if (empty($row['lock_note']) || empty($row['approval']) || empty($row['approved_by']) || (empty($row['approved_on']) && empty($row['approval_pending']))) {
                $errors[$where][] = 'Each row needs lock_note, approval, approved_by and approved_on.';
            } elseif (! User::isPersonalName((string) $row['approved_by'])) {
                $errors[$where][] = "approved_by \"{$row['approved_by']}\" does not identify a person: give the full name of who approved it.";
            }
            if ((($row['carry_over']['fairness'] ?? false) || ($row['carry_over']['translations'] ?? false)) && empty($row['carry_over']['basis'])) {
                $errors[$where][] = 'A carry-over needs its basis (the BCBA decision).';
            }
            if ((($row['carry_over']['fairness'] ?? false) || ($row['carry_over']['translations'] ?? false)) && empty($row['carry_over']['reference'])) {
                $errors[$where][] = 'A carry-over needs its reference (the signed form).';
            }
        }
        if (empty($data['corrections'])) {
            $errors['corrections'][] = 'No corrections in the file.';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $data['corrections'];
    }

    private function fingerprints(array $ids): array
    {
        $fallback = config('examprep.fallback_locale');

        return [
            'stem, options, key and explanations (all locales)' => hash('sha256', DB::table('item_translations')->orderBy('id')
                ->get(['id', 'item_id', 'locale', 'version', 'stem', 'options', 'rationale', 'option_rationales'])->toJson()
                .DB::table('items')->orderBy('id')->get(['id', 'key', 'target_misconception'])->toJson()),
            'language status, reviewers and dates' => hash('sha256', DB::table('item_translations')->where('locale', '!=', $fallback)->orderBy('id')
                ->get(['id', 'language_status', 'language_reviewer', 'language_reviewed_on', 'language_notes', 'status_set_by', 'status_source'])->toJson()),
            'item status and IP' => hash('sha256', DB::table('items')->orderBy('id')->get(['id', 'status', 'ip_clearance'])->toJson()),
            'fairness and IP decisions' => hash('sha256', DB::table('fairness_reviews')->orderBy('id')->get()->toJson().DB::table('ip_clearances')->orderBy('id')->get()->toJson()),
            'other items' => hash('sha256', DB::table('items')->whereNotIn('id', $ids)->orderBy('id')->get()->toJson()),
        ];
    }
}

final class MasterSourceDryRun extends \RuntimeException {}
