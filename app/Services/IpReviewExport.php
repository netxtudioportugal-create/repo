<?php

namespace App\Services;

use App\Enums\ItemStatus;
use App\Models\Item;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;

/**
 * Builds the IP review export: one CSV row per item in use (not retired) of
 * the chosen domains, with the English master, sources, review state and two
 * hashes. Every export is logged (who, when, domains, count, file sha256).
 *
 * - content_hash: what staging stores for the master; IP clearance and
 *   fairness decisions are tied to it. Recomputed from the stored text and
 *   reported when it does not match.
 * - text_sha256: sha256 of stem, options A to D and rationales A to D, one per
 *   line, recomputable from the exported text.
 */
class IpReviewExport
{
    public const DOMAINS = ['F', 'A', 'B', 'C', 'D', 'E'];

    public const DEFAULT_DOMAINS = ['F', 'A', 'B', 'C'];

    private const COLUMNS = [
        'item_code', 'domain', 'task_code', 'task_label', 'master_version', 'content_revision', 'status',
        'ip_clearance_current_master', 'fairness_current_master', 'english_lock_note',
        'stem', 'option_a', 'option_b', 'option_c', 'option_d', 'key',
        'rationale_a', 'rationale_b', 'rationale_c', 'rationale_d',
        'source_standard', 'authority_source', 'authority_version', 'source_checked_on',
        'content_hash', 'content_hash_matches_text', 'text_sha256', 'exported_at', 'exported_from',
    ];

    public function __construct(private ItemImporter $importer) {}

    /**
     * @param  list<string>  $domains
     * @return array{csv: string, count: int, by_domain: array<string,int>, ip: array<string,int>, mismatch: list<string>, filename: string}
     */
    public function build(array $domains, User $by, string $channel = 'console'): array
    {
        if (! $by->hasRole('admin') || ! $by->hasPersonalName()) {
            throw ValidationException::withMessages(['by' => "The export is logged under the account name: give an admin account whose name identifies a person (this account: \"{$by->name}\"). Nothing was exported."]);
        }
        $domains = array_values(array_intersect(self::DOMAINS, array_map(fn ($d) => strtoupper(trim($d)), $domains)));
        $order = array_flip($domains);

        $items = Item::query()
            ->where('status', '!=', ItemStatus::Retired->value)
            ->whereHas('domain', fn ($q) => $q->whereIn('code', $domains))
            ->with('domain', 'task', 'translations', 'fairnessReviews', 'ipClearances')
            ->get()
            ->sortBy(fn (Item $i) => sprintf('%02d %s', $order[$i->domain->code], $i->code))
            ->values();

        $now = now()->utc();
        $from = config('app.env').' '.config('app.url');
        $rows = [];
        $mismatch = [];

        foreach ($items as $item) {
            $en = $item->translations->where('locale', config('examprep.fallback_locale'))->sortByDesc('version')->first();
            $key = $item->getAttribute('key');
            $rationale = fn (string $l) => $l === $key ? $en->rationale : ($en->option_rationales[$l] ?? '');
            $matches = hash_equals((string) $item->content_hash, $this->importer->recomputedHash($item));
            if (! $matches) {
                $mismatch[] = $item->code;
            }
            $fairness = $item->currentFairnessReview();

            $rows[] = [
                $item->code, $item->domain->code, $item->task?->code, $item->task?->label('en-US'), $item->master_version, $item->version,
                $item->status->value, $item->currentIpClearance()?->decision ?? 'pending',
                $fairness ? "{$fairness->decision} (round {$fairness->round}, {$fairness->reviewer}, {$fairness->reviewed_on->toDateString()})".(($co = $item->fairnessCarryOver($fairness)) ? "; kept for master v{$co->to_master_version}, text unchanged (BCBA decision by {$co->decided_by}, {$co->decided_on->toDateString()}; signed form: ".($co->loadMissing('laterReference')->referenceText() ?? 'not cited')."; recorded by ".($co->recorded_by_name ?? $co->loadMissing('recorderNotes')->recordedByFromNotes() ?? 'no named person').")" : '') : 'pending',
                $en->language_notes,
                $en->stem, $en->options['A'], $en->options['B'], $en->options['C'], $en->options['D'], $key,
                $rationale('A'), $rationale('B'), $rationale('C'), $rationale('D'),
                $item->source_ref, $item->authority_source, $item->authority_version, $item->source_checked_on?->toDateString(),
                $item->content_hash, $matches ? 'yes' : 'NO', $item->textSha256(), $now->format('Y-m-d\TH:i:s\Z'), $from,
            ];
        }

        $csv = fopen('php://temp', 'w+');
        fwrite($csv, "\xEF\xBB\xBF"); // UTF-8 BOM, so spreadsheet apps read accents and Cyrillic correctly
        fputcsv($csv, self::COLUMNS);
        foreach ($rows as $row) {
            fputcsv($csv, $row);
        }
        rewind($csv);
        $content = stream_get_contents($csv);

        DB::table('ip_review_exports')->insert([
            'user_id' => $by->id,
            'exported_by' => $by->name,
            'channel' => $channel,
            'domains' => implode(',', $domains),
            'item_count' => count($rows),
            'file_sha256' => hash('sha256', $content),
            'hashes_match' => $mismatch === [],
            'created_at' => $now,
        ]);

        return [
            'csv' => $content,
            'count' => count($rows),
            'by_domain' => collect($rows)->countBy(fn ($r) => $r[1])->all(),
            'ip' => collect($rows)->countBy(fn ($r) => $r[7])->all(),
            'mismatch' => $mismatch,
            'filename' => 'ip-review-'.implode('', $domains).'-'.$now->format('Y-m-d-His').'Z.csv',
        ];
    }
}
