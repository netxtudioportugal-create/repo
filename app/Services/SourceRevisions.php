<?php

namespace App\Services;

use App\Enums\ItemStatus;
use App\Models\Item;
use App\Models\ItemSourceRevision;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Source record revisions (authority_source, authority_version,
 * source_checked_on) from a signed approval.
 *
 * - These fields are not part of the text or of content_hash, so a revision
 *   raises no master_version and no content revision, and leaves
 *   content_hash, the text hash, fairness, IP and status as they are.
 * - Each change is a dated row in item_source_revisions with the old value,
 *   the new value and the approval it was made under.
 * - The file names the value it expects in staging. If staging holds
 *   anything else, nothing is written.
 * - Re-running the file changes nothing (the value is already in place and
 *   its revision is recorded).
 * - All or nothing.
 */
class SourceRevisions
{
    public function __construct(private ItemImporter $importer) {}

    /** @return array{recorded: list<string>, unchanged: list<string>, untouched: array<string, bool>} */
    public function apply(array $data, bool $dryRun = false, ?string $source = null): array
    {
        $rows = $this->rows($data);
        $report = ['recorded' => [], 'unchanged' => [], 'untouched' => []];
        $errors = [];

        $items = Item::whereIn('code', collect($rows)->pluck('item_code')->unique())->with('translations', 'domain', 'task')->get()->keyBy('code');
        foreach (collect($rows)->pluck('item_code')->unique()->diff($items->keys()) as $code) {
            $errors[$code][] = 'Not in staging.';
        }
        foreach ($items as $code => $item) {
            if ($item->status === ItemStatus::Retired) {
                $errors[$code][] = 'Retired item: its source record is not revised.';
            }
            if (! hash_equals((string) $item->content_hash, $this->importer->recomputedHash($item))) {
                $errors[$code][] = 'content_hash does not match the text in staging; repair that first.';
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        try {
            DB::transaction(function () use ($rows, $items, $dryRun, $source, &$report, &$errors) {
                $before = $this->fingerprints($items->pluck('id')->all());

                foreach ($rows as $row) {
                    $item = $items[$row['item_code']]->fresh();
                    $id = "{$row['item_code']}|{$row['field']}";
                    $stored = self::value($item, $row['field']);

                    if ($stored === $row['new_value']) {
                        $recorded = ItemSourceRevision::where(['item_id' => $item->id, 'field' => $row['field'], 'new_value' => $row['new_value']])->exists();
                        $recorded
                            ? $report['unchanged'][] = $id
                            : $errors[$id][] = 'Staging already holds the new value, but no revision records it. Nothing was written.';

                        continue;
                    }
                    if ($stored !== $row['current_value']) {
                        $errors[$id][] = 'Staging holds '.self::show($stored).', the file expects '.self::show($row['current_value']).'. Nothing was written.';

                        continue;
                    }

                    $item->forceFill([$row['field'] => $row['new_value']])->save();
                    ItemSourceRevision::create([
                        'item_id' => $item->id,
                        'field' => $row['field'],
                        'old_value' => $stored,
                        'new_value' => $row['new_value'],
                        'approved_in' => $row['approved_in'],
                        'approved_on' => $row['approved_on'],
                        'master_version' => $item->master_version,
                        'item_version' => $item->version,
                        'content_hash' => $item->content_hash,
                        'recorded_from' => $source,
                    ]);
                    $report['recorded'][] = $id;
                }

                $after = $this->fingerprints($items->pluck('id')->all());
                foreach ($before as $what => $value) {
                    $report['untouched'][$what] = $value === $after[$what];
                }
                if ($errors) {
                    throw ValidationException::withMessages($errors);
                }
                if (in_array(false, $report['untouched'], true)) {
                    throw new \RuntimeException('A text, version, hash or decision field changed. Nothing was written.');
                }
                if ($dryRun) {
                    throw new SourceRevisionsDryRun;
                }
            });
        } catch (SourceRevisionsDryRun) {
            // dry run: nothing written, report kept
        }

        return $report;
    }

    /** The stored value as text: a date as YYYY-MM-DD, blank as null. */
    private static function value(Item $item, string $field): ?string
    {
        $value = $item->getAttribute($field);
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return ($value === null || $value === '') ? null : (string) $value;
    }

    private static function show(?string $value): string
    {
        return $value === null ? '(blank)' : '"'.$value.'"';
    }

    private function rows(array $data): array
    {
        $errors = [];
        $rows = [];
        foreach ($data['revisions'] ?? [] as $i => $row) {
            $where = "revisions.{$i}";
            if (empty($row['item_code'])) {
                $errors[$where][] = 'item_code is required.';
            }
            if (! in_array($row['field'] ?? null, ItemSourceRevision::FIELDS, true)) {
                $errors[$where][] = 'Only '.implode(', ', ItemSourceRevision::FIELDS).' can be revised here; anything in the text or content_hash needs a new master.';
            }
            if (! array_key_exists('current_value', $row) || ! array_key_exists('new_value', $row) || empty($row['approved_in']) || empty($row['approved_on'])) {
                $errors[$where][] = 'Each revision needs current_value, new_value, approved_in and approved_on.';
            }
            if (($row['field'] ?? null) === 'source_checked_on' && $row['new_value'] !== null) {
                $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $row['new_value']);
                if (! $date || $date->format('Y-m-d') !== $row['new_value']) {
                    $errors[$where][] = 'source_checked_on must be a real date written as YYYY-MM-DD.';
                }
            }
            if (($row['new_value'] ?? null) === ($row['current_value'] ?? null)) {
                $errors[$where][] = 'The new value is the current value.';
            }
            $rows[] = $row;
        }
        $dupes = collect($rows)->countBy(fn ($r) => ($r['item_code'] ?? '').'|'.($r['field'] ?? ''))->filter(fn ($n) => $n > 1)->keys();
        foreach ($dupes as $dupe) {
            $errors[$dupe][] = 'The same field of the same item appears twice.';
        }
        if (! $rows) {
            $errors['revisions'][] = 'No revisions in the file.';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $rows;
    }

    /** What a source revision must not touch. */
    private function fingerprints(array $ids): array
    {
        $items = DB::table('items')->whereIn('id', $ids)->orderBy('id')
            ->get(['id', 'version', 'master_version', 'content_hash', 'source_ref', 'key', 'target_misconception', 'status', 'ip_clearance', 'source_review_hold']);

        return [
            'master_version, content revision, content_hash, status, IP' => hash('sha256', $items->toJson()),
            'text hash (stem, options, rationales)' => hash('sha256', Item::whereIn('id', $ids)->with('translations')->orderBy('id')->get()->map->textSha256()->toJson()),
            'language records' => hash('sha256', DB::table('item_translations')->orderBy('id')->get()->toJson()),
            'fairness and IP decisions' => hash('sha256', DB::table('fairness_reviews')->orderBy('id')->get()->toJson().DB::table('ip_clearances')->orderBy('id')->get()->toJson()),
            'other items' => hash('sha256', DB::table('items')->whereNotIn('id', $ids)->orderBy('id')->get()->toJson()),
        ];
    }
}

final class SourceRevisionsDryRun extends \RuntimeException {}
