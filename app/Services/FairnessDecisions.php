<?php

namespace App\Services;

use App\Models\FairnessReview;
use App\Models\Item;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Records fairness decisions transcribed from signed review packets.
 *
 * - Each item's last decision is linked to the master it was checked against
 *   (master_version, content revision, content hash). It covers the item only
 *   while the master stays the same; a changed master needs a new decision.
 *   Earlier rounds (texts that never reached staging) get no link.
 * - Every item must already be in staging. The English version of the
 *   item's last decision must be the version in staging: its English row
 *   notes must name it ("v1.3") and, when the packet prints a fingerprint,
 *   carry that fingerprint. Otherwise nothing is recorded.
 * - One row per item and round. A recorded decision is never changed:
 *   re-running with the same content changes nothing; different content is
 *   refused.
 * - Item status, BCBA, release and language fields are never written.
 * - All or nothing.
 */
class FairnessDecisions
{
    private const DECISIONS = ['approve', 'revise', 'reject'];

    /** @return array{recorded: list<string>, unchanged: list<string>, final: array<string, string>, untouched: bool} */
    public function record(array $data, bool $dryRun = false, ?string $source = null): array
    {
        $rows = $this->rows($data);
        $report = ['recorded' => [], 'completed' => [], 'unchanged' => [], 'final' => [], 'untouched' => true, 'tied' => []];
        $errors = [];

        $items = Item::whereIn('code', collect($rows)->pluck('item_code')->unique())->with('translations')->get()->keyBy('code');
        $missing = collect($rows)->pluck('item_code')->unique()->diff($items->keys());
        if ($missing->isNotEmpty()) {
            throw ValidationException::withMessages(['items' => 'Not in staging yet: '.$missing->sort()->join(', ').'. Import these items first; nothing was recorded.']);
        }

        // The last round per item must be about the English version now in staging.
        foreach (collect($rows)->groupBy('item_code') as $code => $decisions) {
            $last = $decisions->sortBy('round')->last();
            $english = $items[$code]->translations->where('locale', config('examprep.fallback_locale'))->sortByDesc('version')->first();

            if (isset($last['stem'])) {
                // The packet prints the text: compare it with the English text in staging.
                foreach ($this->textDifferences($last, $english, $items[$code]->getAttribute('key')) as $difference) {
                    $errors[$code][] = "{$difference} Nothing was recorded.";
                }
            } else {
                // Otherwise the English row notes must name the version the packet names.
                $notes = (string) $english?->language_notes;
                if (! preg_match('/\bv'.preg_quote($last['english_version'], '/').'\b/', $notes)) {
                    $errors[$code][] = "The last decision is on English v{$last['english_version']}, but the English text in staging is not marked v{$last['english_version']} (notes: \"{$notes}\"). Nothing was recorded.";
                }
            }
            // A fingerprint printed in the packet must be the one in the English lock note.
            if (! empty($last['fingerprint']) && ! str_contains((string) $english?->language_notes, $last['fingerprint'])) {
                $errors[$code][] = "The packet fingerprint {$last['fingerprint']} is not the one in staging. Nothing was recorded.";
            }
            // The file may name the English text hash the decision was taken on.
            if (! empty($last['text_sha256']) && ! str_starts_with((string) $items[$code]->textSha256(), $last['text_sha256'])) {
                $errors[$code][] = "The decision is on text hash {$last['text_sha256']}, the English text in staging has ".substr((string) $items[$code]->textSha256(), 0, 12).'. Nothing was recorded.';
            }
            $report['final'][$code] = "{$last['decision']} (round {$last['round']}, v{$last['english_version']})";
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        try {
            DB::transaction(function () use ($rows, $items, $dryRun, $source, &$report, &$errors) {
                $before = $this->untouched();

                foreach ($rows as $row) {
                    $item = $items[$row['item_code']];
                    $id = "{$row['item_code']}|round {$row['round']}";
                    $values = [
                        'english_version' => $row['english_version'],
                        'fingerprint' => $row['fingerprint'],
                        'checks' => $row['checks'],
                        'decision' => $row['decision'],
                        'note' => $row['note'],
                        'reviewer' => $row['reviewer'],
                        'reviewed_on' => $row['reviewed_on'],
                        'independence_confirmed' => $row['independence_confirmed'],
                        'packet' => $row['packet'],
                    ];

                    $existing = FairnessReview::where(['item_id' => $item->id, 'round' => $row['round']])->first();
                    if ($existing) {
                        // Already recorded: the master the stored decision is tied to, so a repeated run can be checked too.
                        $report['tied'][$id] = ['decision' => $existing->decision, 'content_hash' => $existing->content_hash];
                        $stored = $existing->only(array_keys($values));
                        $stored['reviewed_on'] = $existing->reviewed_on->toDateString();
                        if ($stored == $values) {
                            $report['unchanged'][] = $id;
                        } elseif ($this->completes($existing, $stored, $values, $item)) {
                            // The signed packet arrived after a decision-only entry: the same
                            // decision gets its checks and independence statement, nothing else.
                            $existing->forceFill([
                                'checks' => $values['checks'],
                                'independence_confirmed' => $values['independence_confirmed'],
                                'note' => $values['note'],
                                'packet' => $values['packet'],
                                'recorded_from' => trim(($existing->recorded_from ?? '').'; checks transcribed from '.$values['packet'].' at '.now()->utc()->format('Y-m-d H:i').' UTC', '; '),
                            ])->save();
                            $report['completed'][] = $id;
                        } else {
                            $errors[$id][] = 'A different decision is already recorded for this round. Recorded decisions are never changed.';
                        }

                        continue;
                    }

                    $isLast = $row['round'] === collect($rows)->where('item_code', $row['item_code'])->max('round');
                    FairnessReview::create($values + [
                        'item_id' => $item->id,
                        'round' => $row['round'],
                        'recorded_from' => $source,
                        'master_version' => $isLast ? $item->master_version : null,
                        'item_version' => $isLast ? $item->version : null,
                        'content_hash' => $isLast ? $item->content_hash : null,
                    ]);
                    $report['recorded'][] = $id;
                    $report['tied'][$id] = ['decision' => $row['decision'], 'content_hash' => $isLast ? $item->content_hash : null];
                }

                if ($errors) {
                    throw ValidationException::withMessages($errors);
                }
                if ($before !== $this->untouched()) {
                    throw new \RuntimeException('Item or language records changed. Nothing was recorded.');
                }
                if ($dryRun) {
                    throw new FairnessDryRun;
                }
            });
        } catch (FairnessDryRun) {
            // dry run: nothing written, report kept
        }

        return $report;
    }

    /**
     * A decision-only entry (checks not transcribed) is completed by the signed
     * packet only when the decision, reviewer, date, round and English version are
     * the same, the packet has all six checks, and the entry is on the current master.
     */
    private function completes(FairnessReview $existing, array $stored, array $values, Item $item): bool
    {
        $same = fn (string $k) => $stored[$k] == $values[$k];

        return $existing->checks === null
            && $values['checks'] !== null
            && $values['independence_confirmed'] === true
            && $same('decision') && $same('reviewer') && $same('reviewed_on') && $same('english_version')
            && ($values['note'] === null || $stored['note'] === null || $same('note'))
            && $existing->coversCurrentMaster($item);
    }

    private static function isDate(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value;
    }

    /** Flattens rounds into rows and checks their shape. */
    private function rows(array $data): array
    {
        $errors = [];
        $rows = [];
        $checks = array_keys(FairnessReview::CHECKS);

        foreach ($data['rounds'] ?? [] as $r => $round) {
            // A round taken from a file that states only the decision (packet not attached):
            // checks and independence stay null (not transcribed), never "ok".
            $decisionOnly = ($round['checks_transcribed'] ?? true) === false;
            if ($decisionOnly && empty($round['source_note'])) {
                $errors["rounds.{$r}"][] = 'A round without transcribed checks needs a source_note saying where the decision comes from.';
            }
            if (empty($round['signed_by']) || empty($round['signed_on']) || empty($round['packet'])
                || (! $decisionOnly && ($round['independence_confirmed'] ?? false) !== true)) {
                $errors["rounds.{$r}"][] = 'Each round needs a signature, a date, the packet and the independence statement.';
            } elseif (! User::isPersonalName((string) $round['signed_by'])) {
                $errors["rounds.{$r}"][] = "signed_by \"{$round['signed_by']}\" does not identify a person: give the full name of who signed the packet.";
            } elseif (! self::isDate($round['signed_on'])) {
                // The signed date (on the packet) is a calendar date, separate from the record time.
                $errors["rounds.{$r}"][] = 'The signed date must be a real date written as YYYY-MM-DD.';
            }
            foreach ($round['decisions'] ?? [] as $d => $decision) {
                $where = "rounds.{$r}.decisions.{$d}";
                if (! in_array($decision['decision'] ?? null, self::DECISIONS, true)) {
                    $errors[$where][] = 'Decision must be approve, revise or reject.';
                }
                if ($decisionOnly) {
                    if (($decision['checks'] ?? null) !== null) {
                        $errors[$where][] = 'This round has no transcribed checks: leave checks null.';
                    }
                } elseif (array_keys($decision['checks'] ?? []) !== $checks || array_diff($decision['checks'], ['ok', 'issue'])) {
                    $errors[$where][] = 'All six checks must be ok or issue.';
                }
                if (in_array($decision['decision'] ?? null, ['revise', 'reject'], true) && empty($decision['note'])) {
                    $errors[$where][] = 'Revise or Reject needs the reviewer\'s note.';
                }
                $rows[] = $decision + ['checks' => null, 'fingerprint' => null, 'note' => null] + [
                    'round' => (int) $round['round'],
                    'reviewer' => $round['signed_by'],
                    'reviewed_on' => $round['signed_on'],
                    'independence_confirmed' => $decisionOnly ? (($round['independence_confirmed'] ?? null) === true ?: null) : true,
                    'packet' => $decisionOnly ? "{$round['packet']} ({$round['source_note']})" : $round['packet'],
                ];
            }
        }

        $dupes = collect($rows)->countBy(fn ($r) => "{$r['item_code']}|{$r['round']}")->filter(fn ($n) => $n > 1)->keys();
        foreach ($dupes as $dupe) {
            $errors[$dupe][] = 'The same item appears twice in one round.';
        }
        if (! $rows) {
            $errors['rounds'][] = 'No decisions in the file.';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $rows;
    }

    /** Differences between the item as printed in the packet and the English text in staging. */
    private function textDifferences(array $printed, $english, string $key): array
    {
        $out = [];
        $flat = fn (?string $t) => preg_replace('/\s+/u', ' ', trim((string) $t));

        if ($flat($printed['stem']) !== $flat($english?->stem)) {
            $out[] = 'The question in the packet is not the English question in staging.';
        }
        foreach ($printed['option_lengths'] ?? [] as $label => $length) {
            if (mb_strlen((string) ($english?->options[$label] ?? '')) !== (int) $length) {
                $out[] = "Option {$label} has {$length} characters in the packet but not in staging.";
            }
        }
        foreach ($printed['options'] ?? [] as $label => $text) {
            if ($flat($text) !== $flat($english?->options[$label] ?? null)) {
                $out[] = "Option {$label} in the packet is not option {$label} in staging.";
            }
        }
        if (isset($printed['key']) && $printed['key'] !== $key) {
            $out[] = "The packet's key is {$printed['key']}, staging's key is {$key}.";
        }
        // A packet that prints the explanation under review must match it word for word.
        if (isset($printed['key_rationale']) && $flat($printed['key_rationale']) !== $flat($english?->rationale)) {
            $out[] = 'The key explanation in the packet is not the English key explanation in staging (the decision is on another master).';
        }

        return $out;
    }

    private function untouched(): string
    {
        return hash('sha256', DB::table('items')->orderBy('id')->get()->toJson().DB::table('item_translations')->orderBy('id')->get()->toJson());
    }
}

final class FairnessDryRun extends \RuntimeException {}
