<?php

namespace App\Services;

use App\Models\Item;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * English lock notes, from the signed lock records, on en-US master rows.
 *
 * - For each row: staging must show the same master_version and the full
 *   text hash (Item::textSha256) the row names. If either differs, the note
 *   is not added for that item and it is reported.
 * - The note is written exactly as given, into the en-US row's notes. A
 *   different note already there is never overwritten.
 * - Nothing else changes: no text, no master_version, no content revision,
 *   no status, fairness, IP, BCBA or release field.
 */
class EnglishLockNotes
{
    /** @return array{written: list<string>, unchanged: list<string>, held: array<string, string>, untouched: array<string, bool>} */
    public function apply(array $data, bool $dryRun = false): array
    {
        $rows = $this->rows($data);
        $fallback = config('examprep.fallback_locale');
        $report = ['written' => [], 'unchanged' => [], 'held' => [], 'untouched' => []];

        try {
            DB::transaction(function () use ($rows, $fallback, $dryRun, &$report) {
                $before = $this->fingerprints();

                foreach ($rows as $row) {
                    $code = $row['item_code'];
                    $item = Item::where('code', $code)->with('translations')->first();
                    $english = $item?->translations->where('locale', $fallback)->sortByDesc('version')->first();

                    $reason = match (true) {
                        ! $item || ! $english => 'not in staging',
                        $item->master_version !== (int) $row['master_version'] => "staging has master_version {$item->master_version}, the row says {$row['master_version']}",
                        ! hash_equals($item->textSha256(), $row['text_sha256']) => 'staging text hash is '.$item->textSha256().', the row says '.$row['text_sha256'],
                        filled($english->language_notes) && $english->language_notes !== $row['english_lock_note'] => 'the English row already has a different note: "'.$english->language_notes.'"',
                        default => null,
                    };
                    if ($reason) {
                        $report['held'][$code] = $reason;

                        continue;
                    }
                    if ($english->language_notes === $row['english_lock_note']) {
                        $report['unchanged'][] = $code;

                        continue;
                    }

                    DB::table('item_translations')->where('id', $english->id)->update(['language_notes' => $row['english_lock_note'], 'updated_at' => now()]);
                    $report['written'][] = $code;
                }

                $after = $this->fingerprints();
                foreach ($before as $what => $value) {
                    $report['untouched'][$what] = $value === $after[$what];
                }
                if (in_array(false, $report['untouched'], true)) {
                    throw new \RuntimeException('Something other than the English notes changed. Nothing was written.');
                }
                if ($dryRun) {
                    throw new LockNotesDryRun;
                }
            });
        } catch (LockNotesDryRun) {
            // dry run: nothing written, report kept
        }

        return $report;
    }

    private function rows(array $data): array
    {
        $errors = [];
        foreach ($data['notes'] ?? [] as $i => $row) {
            if (($row['locale'] ?? null) !== config('examprep.fallback_locale')) {
                $errors["notes.{$i}"][] = 'Lock notes go on en-US rows only.';
            }
            if (empty($row['item_code']) || empty($row['master_version']) || empty($row['english_lock_note'])
                || ! preg_match('/^[0-9a-f]{64}$/', (string) ($row['text_sha256'] ?? ''))) {
                $errors["notes.{$i}"][] = 'Each row needs item_code, master_version, the full text_sha256 (64 hex) and the note.';
            }
        }
        $dupes = collect($data['notes'] ?? [])->countBy('item_code')->filter(fn ($n) => $n > 1)->keys();
        foreach ($dupes as $dupe) {
            $errors[$dupe][] = 'The same item appears twice.';
        }
        if (empty($data['notes'])) {
            $errors['notes'][] = 'No notes in the file.';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $data['notes'];
    }

    private function fingerprints(): array
    {
        $fallback = config('examprep.fallback_locale');

        return [
            'items (versions, hashes, status, IP, sources)' => hash('sha256', DB::table('items')->orderBy('id')->get()->toJson()),
            'English text (stem, options, rationales, versions)' => hash('sha256', DB::table('item_translations')->where('locale', $fallback)->orderBy('id')
                ->get(['id', 'item_id', 'version', 'stem', 'options', 'rationale', 'option_rationales', 'source_master_version', 'language_status'])->toJson()),
            'translations' => hash('sha256', DB::table('item_translations')->where('locale', '!=', $fallback)->orderBy('id')->get()->toJson()),
            'fairness and IP decisions' => hash('sha256', DB::table('fairness_reviews')->orderBy('id')->get()->toJson().DB::table('ip_clearances')->orderBy('id')->get()->toJson()),
        ];
    }
}

final class LockNotesDryRun extends \RuntimeException {}
