<?php

namespace App\Services;

use App\Enums\LanguageStatus;
use App\Models\Item;
use App\Models\ItemTranslation;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Normalizer;

/**
 * Applies a corrections and approvals file to existing language records.
 *
 * Text changes
 * - Each change names one field of one language record, the text it must
 *   hold now and the text that replaces it. The current text is compared
 *   after Unicode NFC; any mismatch stops the whole file and nothing changes.
 * - All changes for the same record and new version become ONE new version
 *   of that record. Every other field is copied unchanged from the current
 *   version, which stays as history.
 * - The new version gets the status, reviewer, date and notes of its rows.
 *
 * Language status
 * - Sets status, reviewer and date on an existing record (the current one,
 *   or a named version). No text changes.
 * - A status set by a language reviewer in staging is never overwritten.
 *
 * Always
 * - Only language records of locales other than en-US. English masters,
 *   keys, option order and the items table are never written.
 * - The record must be made from the current master (not stale).
 * - All or nothing, and safe to run again: rows already applied are reported
 *   as unchanged.
 */
class LanguageCorrections
{
    private const FIELDS = ['stem', 'option_text', 'option_rationale'];

    /** @var array<string, list<string>> */
    private array $errors = [];

    private string $source = 'corrections file';

    /**
     * @param  list<string>|null  $protectedLocales  locales whose records must not change (checked after applying).
     *                                               Default: every locale the file does not name, en-US always.
     * @return array{versions: array{created: list<string>, unchanged: list<string>}, statuses: array{updated: list<string>, unchanged: list<string>, kept_reviewer_decision: list<string>}, untouched: array<string, bool>}
     */
    public function apply(array $file, bool $dryRun = false, ?array $protectedLocales = null, ?string $source = null): array
    {
        $this->source = $source ?? 'corrections file';
        $changes = $file['text_changes'] ?? [];
        $statuses = $file['language_status'] ?? [];
        $this->errors = [];
        $this->validateShape($changes, $statuses);

        $report = [
            'versions' => ['created' => [], 'unchanged' => []],
            'statuses' => ['updated' => [], 'unchanged' => [], 'kept_reviewer_decision' => []],
            'untouched' => [],
        ];
        $named = collect([...$changes, ...$statuses])->pluck('locale')->unique()->values()->all();
        $protectedLocales ??= array_values(array_diff(array_keys(config('examprep.locales')), $named));
        // In the locales the file names, only the records it lists may change.
        $listed = collect([...$changes, ...$statuses])->map(fn ($r) => "{$r['item_code']}|{$r['locale']}")->unique()->values()->all();

        try {
            DB::transaction(function () use ($changes, $statuses, $dryRun, $protectedLocales, $named, $listed, &$report) {
                $before = $this->fingerprints($protectedLocales, $named, $listed);

                $groups = collect($changes)->groupBy(fn ($c) => "{$c['item_code']}|{$c['locale']}|{$c['new_version']}");
                foreach ($groups as $rows) {
                    $this->newVersion($rows, $report);
                }

                foreach ($statuses as $i => $row) {
                    $this->status($row, $i, $report);
                }

                if ($this->errors) {
                    throw ValidationException::withMessages($this->errors);
                }

                $after = $this->fingerprints($protectedLocales, $named, $listed);
                foreach ($before as $what => $hash) {
                    $report['untouched'][$what] = hash_equals($hash, $after[$what]);
                }
                if (in_array(false, $report['untouched'], true)) {
                    throw new \RuntimeException('A protected record changed. Nothing was written.');
                }

                if ($dryRun) {
                    throw new CorrectionsDryRun;
                }
            });
        } catch (CorrectionsDryRun) {
            // dry run: nothing written, report kept
        }

        return $report;
    }

    private function newVersion(Collection $rows, array &$report): void
    {
        $first = $rows->first();
        $id = "{$first['item_code']}|{$first['locale']}|v{$first['new_version']}";

        if ($rows->pluck('current_version')->unique()->count() > 1) {
            $this->errors[$id][] = 'The rows for this new version name different current versions.';

            return;
        }
        foreach (['language_status', 'language_reviewer', 'language_reviewed_on'] as $field) {
            if ($rows->pluck($field)->unique()->count() > 1) {
                $this->errors[$id][] = "The rows for this new version disagree on {$field}.";

                return;
            }
        }

        $item = Item::where('code', $first['item_code'])->with('translations')->first();
        if (! $item) {
            $this->errors[$id][] = 'Item not found.';

            return;
        }

        $records = $item->translations->where('locale', $first['locale'])->keyBy('version');
        $current = $records->sortKeysDesc()->first();
        $existing = $records->get($first['new_version']);
        $key = $item->getAttribute('key');

        // Already applied: the new version exists with the new text.
        if ($existing && $existing->version === $current?->version) {
            $base = $records->get($first['current_version']);
            if ($base && $this->build($base, $rows, $key, $id, checkCurrent: false) == $existing->only(['stem', 'options', 'rationale', 'option_rationales'])) {
                $report['versions']['unchanged'][] = $id;

                return;
            }
            $this->errors[$id][] = "Version {$first['new_version']} already exists with different text. Nothing was changed.";

            return;
        }

        if (! $current || $current->version !== (int) $first['current_version']) {
            $this->errors[$id][] = "The current version in staging is v{$current?->version}, not v{$first['current_version']}. Nothing was changed.";

            return;
        }
        if ($existing) {
            $this->errors[$id][] = "Version {$first['new_version']} already exists. Nothing was changed.";

            return;
        }
        if ((int) $first['new_version'] !== $current->version + 1) {
            $this->errors[$id][] = 'The new version must be v'.($current->version + 1).'.';

            return;
        }
        if ($current->isStale() || $current->source_master_version !== $item->master_version) {
            $this->errors[$id][] = 'The current version was made from an older English master. Import an updated translation first.';

            return;
        }

        $text = $this->build($current, $rows, $key, $id, checkCurrent: true);
        if ($text === null) {
            return;
        }

        $notes = $rows->pluck('language_notes')->filter()->unique()->join(' ');

        ItemTranslation::create($text + [
            'item_id' => $item->id,
            'locale' => $current->locale,
            'version' => (int) $first['new_version'],
            'source_master_version' => $current->source_master_version,
            'language_status' => $first['language_status'],
            'language_reviewer' => $first['language_reviewer'],
            'language_reviewed_on' => $first['language_reviewed_on'],
            'language_notes' => $notes !== '' ? $notes : $current->language_notes,
            'import_sequence' => $current->import_sequence,
            'status_source' => $this->source,
        ]);

        $report['versions']['created'][] = $id;
    }

    /** The current text with the listed fields replaced. Null (and errors recorded) when a current text does not match. */
    private function build(ItemTranslation $base, Collection $rows, string $key, string $id, bool $checkCurrent): ?array
    {
        $text = $base->only(['stem', 'options', 'rationale', 'option_rationales']);
        $ok = true;

        foreach ($rows as $row) {
            $label = $row['option'] ?? null;
            if (($row['is_key'] ?? false) && $label !== $key) {
                $this->errors[$id][] = "Row {$row['row']}: option {$label} is marked as the key, but the key of the master is {$key}.";
                $ok = false;

                continue;
            }
            if ($base->isRationaleOnly() && $row['field'] !== 'option_rationale') {
                $this->errors[$id][] = "Row {$row['row']}: this record translates the rationales only (Mirror Mode); its question and options are shown in English. Only option_rationale can be corrected.";
                $ok = false;

                continue;
            }

            [$get, $set] = match ($row['field']) {
                'stem' => [fn () => $text['stem'], function ($v) use (&$text) {
                    $text['stem'] = $v;
                }],
                'option_text' => [fn () => $text['options'][$label] ?? null, function ($v) use (&$text, $label) {
                    $text['options'][$label] = $v;
                }],
                'option_rationale' => $label === $key
                    ? [fn () => $text['rationale'], function ($v) use (&$text) {
                        $text['rationale'] = $v;
                    }]
                    : [fn () => $text['option_rationales'][$label] ?? null, function ($v) use (&$text, $label) {
                        $text['option_rationales'][$label] = $v;
                    }],
            };

            if ($checkCurrent && ! $this->same($get(), $row['current_text'])) {
                $this->errors[$id][] = "Row {$row['row']}: the text in staging is not the expected current text. Nothing was changed.";
                $ok = false;

                continue;
            }

            $set($row['new_text']);
        }

        return $ok ? $text : null;
    }

    private function status(array $row, int $i, array &$report): void
    {
        $item = Item::where('code', $row['item_code'])->with('translations')->first();
        $records = $item?->translations->where('locale', $row['locale'])->sortByDesc('version')->values();
        $current = $records?->first();
        $record = $row['version'] === null ? $current : $records?->firstWhere('version', (int) $row['version']);
        $id = "{$row['item_code']}|{$row['locale']}|v".($record?->version ?? $row['version'] ?? '?');

        if (! $record) {
            $this->errors["language_status.{$i}"][] = "{$id}: record not found.";

            return;
        }
        if ($record->id !== $current->id) {
            $this->errors["language_status.{$i}"][] = "{$id} is not the current version (v{$current->version}).";

            return;
        }
        if ($record->isStale() || $record->source_master_version !== $item->master_version) {
            $this->errors["language_status.{$i}"][] = "{$id} was made from an older English master.";

            return;
        }

        $target = [
            'language_status' => LanguageStatus::from($row['language_status']),
            'language_reviewer' => $row['language_reviewer'],
            'language_reviewed_on' => $row['language_reviewed_on'],
        ];

        if ($record->language_status === $target['language_status']
            && $record->language_reviewer === $target['language_reviewer']
            && $record->language_reviewed_on?->toDateString() === $target['language_reviewed_on']) {
            $report['statuses']['unchanged'][] = $id;

            return;
        }

        // A decision taken by a language reviewer in staging stands.
        if ($record->status_set_by !== null) {
            $report['statuses']['kept_reviewer_decision'][] = "{$id} ({$record->language_status->value}, {$record->language_reviewer})";

            return;
        }

        $record->update($target + [
            'language_notes' => $record->language_notes ?: ($row['basis'] ?? null),
            'status_source' => $this->source,
        ]);
        $report['statuses']['updated'][] = $id;
    }

    private function validateShape(array $changes, array $statuses): void
    {
        $errors = [];
        $settable = LanguageStatus::settable();
        $fallback = config('examprep.fallback_locale');
        $locales = array_keys(config('examprep.locales'));

        foreach ($changes as $i => $c) {
            $where = "text_changes.{$i}";
            if (! in_array($c['locale'] ?? null, $locales, true) || ($c['locale'] ?? null) === $fallback) {
                $errors[$where][] = 'Only language records (not en-US) can be corrected here.';
            }
            if (! in_array($c['field'] ?? null, self::FIELDS, true)
                || (($c['field'] ?? null) !== 'stem' && ! in_array($c['option'] ?? null, ['A', 'B', 'C', 'D'], true))) {
                $errors[$where][] = 'Field must be stem, or option A to D text or rationale.';
            }
            foreach (['current_text', 'new_text'] as $f) {
                if (! is_string($c[$f] ?? null) || trim($c[$f]) === '') {
                    $errors[$where][] = "{$f} is required.";
                }
            }
            if (! in_array($c['language_status'] ?? null, $settable, true)) {
                $errors[$where][] = 'language_status must be draft, in_language_review or approved.';
            }
            if (($c['language_status'] ?? null) === 'approved' && (empty($c['language_reviewer']) || empty($c['language_reviewed_on']))) {
                $errors[$where][] = 'An approval needs a reviewer and a date.';
            }
            if (! empty($c['language_reviewer']) && ! User::isPersonalName((string) $c['language_reviewer'])) {
                $errors[$where][] = "language_reviewer \"{$c['language_reviewer']}\" does not identify a person.";
            }
        }

        $seen = [];
        foreach ($statuses as $i => $s) {
            $where = "language_status.{$i}";
            if (! in_array($s['locale'] ?? null, $locales, true) || ($s['locale'] ?? null) === $fallback) {
                $errors[$where][] = 'Only language records (not en-US) can be set here.';
            }
            if (! in_array($s['language_status'] ?? null, $settable, true)) {
                $errors[$where][] = 'language_status must be draft, in_language_review or approved. Stale is set by the system only.';
            }
            if (($s['language_status'] ?? null) === 'approved' && (empty($s['language_reviewer']) || empty($s['language_reviewed_on']))) {
                $errors[$where][] = 'An approval needs a reviewer and a date.';
            }
            if (! empty($s['language_reviewer']) && ! User::isPersonalName((string) $s['language_reviewer'])) {
                $errors[$where][] = "language_reviewer \"{$s['language_reviewer']}\" does not identify a person.";
            }
            $k = ($s['item_code'] ?? '').'|'.($s['locale'] ?? '');
            if (isset($seen[$k])) {
                $errors[$where][] = "Duplicate record {$k}.";
            }
            $seen[$k] = true;
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function same(?string $staging, string $expected): bool
    {
        return $staging !== null && Normalizer::normalize($staging, Normalizer::FORM_C) === Normalizer::normalize($expected, Normalizer::FORM_C);
    }

    /** Hashes of what must not change: the items table (masters) and the records of each protected locale. */
    private function fingerprints(array $locales, array $named = [], array $listed = []): array
    {
        $out = ['items (English masters, keys, bcba and release fields)' => hash('sha256', DB::table('items')->orderBy('id')->get()->toJson())];
        foreach ($locales as $locale) {
            $out["{$locale} records"] = hash('sha256', DB::table('item_translations')->where('locale', $locale)->orderBy('id')->get()->toJson());
        }

        $codes = DB::table('items')->pluck('code', 'id');
        foreach ($named as $locale) {
            $others = DB::table('item_translations')->where('locale', $locale)->orderBy('id')->get()
                ->reject(fn ($t) => in_array($codes[$t->item_id]."|{$locale}", $listed, true));
            $out["{$locale} records not in the file"] = hash('sha256', $others->values()->toJson());
        }

        return $out;
    }
}

final class CorrectionsDryRun extends \RuntimeException {}
