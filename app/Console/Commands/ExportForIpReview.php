<?php

namespace App\Console\Commands;

use App\Enums\ItemStatus;
use App\Models\Item;
use App\Services\ItemImporter;
use Illuminate\Console\Command;

/**
 * Exports the items in use for IP review: the English master as it is in
 * staging, its sources, its review state and two hashes per item.
 *
 * - content_hash: the hash staging stores for the master (items.content_hash).
 *   IP clearance and fairness decisions are tied to it: a decision covers the
 *   item only while this hash is unchanged.
 * - text_sha256: sha256 of stem, options A to D and rationales A to D, one per
 *   line (UTF-8), the same definition as the "content hash" in the Domain C
 *   file. Anyone can recompute it from the exported text.
 *
 * Read only. Retired items are left out.
 */
class ExportForIpReview extends Command
{
    protected $signature = 'items:export-ip
        {--domains=F,A,B,C : Domains to export, comma separated}
        {--path= : CSV file to write (default: storage/app/exports/ip-review-<date>.csv)}
        {--stdout : Print the CSV instead of writing a file}';

    protected $description = 'Export the items in use (not retired) for IP review, with the staging content hash and a recomputable text hash per item. Read only.';

    private const COLUMNS = [
        'item_code', 'domain', 'task_code', 'task_label', 'master_version', 'content_revision', 'status',
        'ip_clearance_current_master', 'fairness_current_master', 'english_lock_note',
        'stem', 'option_a', 'option_b', 'option_c', 'option_d', 'key',
        'rationale_a', 'rationale_b', 'rationale_c', 'rationale_d',
        'source_standard', 'authority_source', 'authority_version', 'source_checked_on',
        'content_hash', 'content_hash_matches_text', 'text_sha256', 'exported_at', 'exported_from',
    ];

    public function handle(ItemImporter $importer): int
    {
        $domains = array_map('trim', explode(',', strtoupper((string) $this->option('domains'))));
        $order = array_flip($domains);

        $items = Item::query()
            ->where('status', '!=', ItemStatus::Retired->value)
            ->whereHas('domain', fn ($q) => $q->whereIn('code', $domains))
            ->with('domain', 'task', 'translations', 'fairnessReviews', 'ipClearances')
            ->get()
            ->sortBy(fn (Item $i) => sprintf('%02d %s', $order[$i->domain->code], $i->code))
            ->values();

        $now = now()->utc()->format('Y-m-d\TH:i:s\Z');
        $from = config('app.env').' '.config('app.url');
        $rows = [];
        $mismatch = [];

        foreach ($items as $item) {
            $en = $item->translations->where('locale', config('examprep.fallback_locale'))->sortByDesc('version')->first();
            $key = $item->getAttribute('key');
            $rationale = fn (string $l) => $l === $key ? $en->rationale : ($en->option_rationales[$l] ?? '');
            $text = implode("\n", [$en->stem, ...array_map(fn ($l) => $en->options[$l], ['A', 'B', 'C', 'D']), ...array_map($rationale, ['A', 'B', 'C', 'D'])]);
            $matches = hash_equals((string) $item->content_hash, $importer->recomputedHash($item));
            if (! $matches) {
                $mismatch[] = $item->code;
            }
            $fairness = $item->currentFairnessReview();

            $rows[] = [
                $item->code, $item->domain->code, $item->task?->code, $item->task?->label('en-US'), $item->master_version, $item->version,
                $item->status->value, $item->currentIpClearance()?->decision ?? 'pending',
                $fairness ? "{$fairness->decision} (round {$fairness->round}, {$fairness->reviewer}, {$fairness->reviewed_on->toDateString()})" : 'pending',
                $en->language_notes,
                $en->stem, $en->options['A'], $en->options['B'], $en->options['C'], $en->options['D'], $key,
                $rationale('A'), $rationale('B'), $rationale('C'), $rationale('D'),
                $item->source_ref, $item->authority_source, $item->authority_version, $item->source_checked_on?->toDateString(),
                $item->content_hash, $matches ? 'yes' : 'NO', hash('sha256', $text), $now, $from,
            ];
        }

        $csv = fopen('php://temp', 'w+');
        fwrite($csv, "\xEF\xBB\xBF"); // UTF-8 BOM, so spreadsheet apps read the accents and Cyrillic correctly
        fputcsv($csv, self::COLUMNS);
        foreach ($rows as $row) {
            fputcsv($csv, $row);
        }
        rewind($csv);
        $content = stream_get_contents($csv);

        if ($this->option('stdout')) {
            $this->getOutput()->write($content);

            return $mismatch ? self::FAILURE : self::SUCCESS;
        }

        $path = $this->option('path') ?: storage_path('app/exports/ip-review-'.now()->utc()->format('Y-m-d').'.csv');
        @mkdir(dirname($path), 0775, true);
        file_put_contents($path, $content);

        $counts = collect($rows)->countBy(fn ($r) => $r[1]);
        $this->info(count($rows).' item(s) exported to '.$path.' ('.collect($domains)->map(fn ($d) => "{$d} ".($counts[$d] ?? 0))->join(', ').').');
        $this->line('IP clearance on current master: '.collect($rows)->countBy(fn ($r) => $r[7])->map(fn ($n, $k) => "{$k} {$n}")->join(', ').'.');
        $mismatch
            ? $this->error('content_hash does not match the stored text for: '.implode(', ', $mismatch).'.')
            : $this->line('content_hash matches the stored text for every item.');

        return $mismatch ? self::FAILURE : self::SUCCESS;
    }
}
