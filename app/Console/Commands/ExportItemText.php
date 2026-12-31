<?php

namespace App\Console\Commands;

use App\Models\Item;
use App\Services\ItemImporter;
use App\Services\OptionOrder;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The text stored for the named items, to compare with the approved text: one CSV row per item
 * and locale. Read only. What a language record does not hold (stem and options of a
 * rationale-only record) stays blank and is never filled with the English text.
 */
class ExportItemText extends Command
{
    protected $signature = 'items:export-text
        {items* : Item codes, e.g. C-01-001 D-02-001}
        {--path= : CSV file to write (default: storage/app/exports/item-text-<date>.csv)}
        {--stdout : Print the CSV instead of writing a file}';

    protected $description = 'Export the current text of the named items in the five locales, with versions, full hashes, canonical key and language review. Read only.';

    private const COLUMNS = [
        'item_code', 'master_version', 'content_revision', 'item_status', 'canonical_key', 'canonical_key_option_en', 'key_source',
        'text_sha256', 'content_hash', 'content_hash_matches_text',
        'locale', 'record', 'translation_version', 'source_master_version', 'language_status', 'language_reviewer', 'language_reviewed_on',
        'stem', 'option_a', 'option_b', 'option_c', 'option_d', 'rationale_a', 'rationale_b', 'rationale_c', 'rationale_d',
        'exported_at_utc', 'exported_from',
    ];

    public function handle(ItemImporter $importer): int
    {
        $codes = collect($this->argument('items'))->map(fn ($c) => strtoupper(trim($c)))->unique()->values();
        $items = Item::whereIn('code', $codes->all())->with('domain', 'task', 'translations')->get()->keyBy('code');

        if ($missing = $codes->diff($items->keys())->all()) {
            $this->error('Not found: '.implode(', ', $missing).'. Nothing was exported.');

            return self::FAILURE;
        }

        $now = now()->utc();
        $english = config('examprep.fallback_locale');
        $mismatch = [];
        $csv = fopen('php://temp', 'w+');
        fwrite($csv, "\xEF\xBB\xBF"); // UTF-8 BOM, so spreadsheet apps read accents and Cyrillic correctly
        $this->put($csv, self::COLUMNS);

        foreach ($codes as $code) {
            $item = $items[$code];
            $key = $item->getAttribute('key');
            $current = $item->currentTranslations();
            $matches = hash_equals((string) $item->content_hash, $importer->recomputedHash($item));
            if (! $matches) {
                $mismatch[] = $code;
            }

            foreach (array_keys(config('examprep.locales')) as $locale) {
                $t = $current->get($locale);
                $isMaster = $locale === $english;

                $this->put($csv, [
                    $item->code, $item->master_version, $item->version, $item->status->value,
                    $key, $current->get($english)?->options[$key] ?? '', 'master only (letter; no option ID, no key per language)',
                    $item->textSha256(), $item->content_hash, $matches ? 'yes' : 'NO',
                    $locale, match (true) {
                        $t === null => 'NO RECORD',
                        $isMaster => 'English master',
                        $t->isRationaleOnly() => 'translation, rationales only',
                        default => 'translation, full',
                    },
                    // The English row is the master itself: no translation version and no language review.
                    ...($isMaster ? ['', '', '', '', ''] : [
                        $t?->version, $t?->source_master_version, $t?->language_status?->value,
                        $t?->language_reviewer, $t?->language_reviewed_on?->toDateString(),
                    ]),
                    $t?->stem,
                    ...array_map(fn ($l) => $t?->options[$l] ?? '', OptionOrder::CANONICAL),
                    ...array_map(fn ($l) => $l === $key ? $t?->rationale : ($t?->option_rationales[$l] ?? ''), OptionOrder::CANONICAL),
                    $now->format('Y-m-d\TH:i:s\Z'), config('app.env').' '.config('app.url'),
                ]);
            }
        }

        rewind($csv);
        $content = stream_get_contents($csv);
        fclose($csv);

        if ($this->option('stdout')) {
            // Raw: item text must not be read as console formatting tags.
            $this->getOutput()->write($content, false, OutputInterface::OUTPUT_RAW);

            return $mismatch ? self::FAILURE : self::SUCCESS;
        }

        $path = $this->option('path') ?: storage_path('app/exports/item-text-'.$now->format('Y-m-d-His').'Z.csv');
        @mkdir(dirname($path), 0775, true);
        if (file_put_contents($path, $content) === false) {
            $this->error("Could not write {$path}.");

            return self::FAILURE;
        }

        $this->info($codes->count()." item(s) exported to {$path}, sha256 ".hash('sha256', $content).'.');
        $mismatch
            ? $this->error('content_hash does not match the stored text for: '.implode(', ', $mismatch).'.')
            : $this->line('content_hash matches the stored text for every item.');

        return $mismatch ? self::FAILURE : self::SUCCESS;
    }

    /** @param resource $csv */
    private function put($csv, array $row): void
    {
        fputcsv($csv, $row, ',', '"', '');
    }
}
