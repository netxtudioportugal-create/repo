<?php

namespace App\Support;

use App\Enums\ItemStatus;
use App\Models\Item;
use App\Services\ItemImporter;
use Illuminate\Support\Facades\DB;

/**
 * Items whose English text has not changed since the October prototype bank
 * kept the content_hash the original importer wrote, with its own formula
 * (domain, task_code, key, source_ref and the translations block). The current
 * importer compares the stored text, not the stored hash, so it never rewrote
 * it. The text is the same; only the hash format is old.
 *
 * This moves such a hash to the current formula, and moves the IP clearance
 * and fairness decisions tied to the old value with it (same item, same
 * master_version, same revision, same text). It acts only when the stored
 * hash is proven to be the old formula applied to the text stored now; any
 * other mismatch is left alone and reported.
 */
class LegacyContentHash
{
    /** @return array{repaired: list<string>, left: list<string>} */
    public static function repair(): array
    {
        $importer = app(ItemImporter::class);
        $report = ['repaired' => [], 'left' => []];

        // Retired items are out of use and never exported; they are left as they are.
        foreach (Item::where('status', '!=', ItemStatus::Retired->value)->with('domain', 'task', 'translations')->orderBy('id')->get() as $item) {
            $current = $importer->recomputedHash($item);
            if (hash_equals((string) $item->content_hash, $current)) {
                continue;
            }

            if (! hash_equals((string) $item->content_hash, self::originalFormula($item))) {
                $report['left'][] = $item->code;

                continue;
            }

            DB::transaction(function () use ($item, $current) {
                $old = $item->content_hash;
                foreach (['fairness_reviews', 'ip_clearances'] as $table) {
                    DB::table($table)
                        ->where('item_id', $item->id)->where('content_hash', $old)
                        ->where('master_version', $item->master_version)->where('item_version', $item->version)
                        ->update(['content_hash' => $current]);
                }
                DB::table('items')->where('id', $item->id)->update(['content_hash' => $current]);
            });
            $report['repaired'][] = $item->code;
        }

        return $report;
    }

    /** The original importer's hash, applied to the English text stored now (its bank held English only for these items). */
    public static function originalFormula(Item $item): string
    {
        $en = $item->translations->where('locale', config('examprep.fallback_locale'))->sortByDesc('version')->first();

        $content = [
            'domain' => $item->domain->code,
            'task_code' => $item->task?->code,
            'key' => $item->getAttribute('key'),
            'source_ref' => $item->source_ref,
            'translations' => ['en' => [
                'stem' => $en?->stem,
                'options' => $en?->options,
                'rationale' => $en?->rationale,
                'option_rationales' => $en?->option_rationales,
            ]],
        ];

        return hash('sha256', json_encode($content, JSON_UNESCAPED_UNICODE));
    }
}
