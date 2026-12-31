<?php

namespace App\Services;

use App\Enums\ItemStatus;
use App\Enums\LanguageStatus;
use App\Models\Domain;
use App\Models\Item;
use App\Models\ItemTranslation;
use App\Models\Task;
use App\Models\TerminologyTerm;
use Illuminate\Support\Facades\DB;

/**
 * Read-only figures to record as evidence after each import step
 * (Checklist v1.7). Items are those of one domain, or, for a content
 * batch, only the items its step files contain.
 */
class PilotEvidence
{
    /** Item codes of a content batch: every master in its step files. */
    public static function batchCodes(string $batch): array
    {
        $config = config("examprep.pilot.batches.{$batch}");

        return collect($config['steps'])
            ->map(fn ($step) => "{$config['path']}/step-{$step}.json")
            ->map(fn ($f) => json_decode(file_get_contents($f), true, flags: JSON_THROW_ON_ERROR))
            ->flatMap(fn ($d) => [
                ...($d['masters'] ?? []),
                ...($d['corrections']['text_changes'] ?? []),
                ...($d['corrections']['language_status'] ?? []),
                ...($d['source_revisions']['revisions'] ?? []),
                ...($d['master_source_corrections']['corrections'] ?? []),
                ...($d['bcba_approvals']['approvals'] ?? []),
                ...($d['lock_notes']['notes'] ?? []),
                ...collect($d['fairness']['rounds'] ?? [])->flatMap(fn ($r) => $r['decisions'])->all(),
            ])
            ->pluck('item_code')->unique()->sort()->values()->all();
    }

    public function collect(?string $domain = 'F', ?array $codes = null): array
    {
        $allowed = array_keys(config('examprep.locales'));
        $fallback = config('examprep.fallback_locale');

        $inUse = collect()
            ->merge(DB::table('item_translations')->distinct()->pluck('locale'))
            ->merge(DB::table('learners')->distinct()->pluck('locale'))
            ->merge(DB::table('terminology_terms')->distinct()->pluck('locale'))
            ->merge(Domain::all()->flatMap(fn ($d) => array_keys($d->names)))
            ->merge(Task::all()->flatMap(fn ($t) => array_keys($t->labels)))
            ->unique()->sort()->values();

        $items = Item::query()
            ->when($domain !== null, fn ($q) => $q->whereHas('domain', fn ($q) => $q->where('code', $domain)))
            ->when($codes !== null, fn ($q) => $q->whereIn('code', $codes))
            ->with('domain', 'task', 'translations', 'fairnessReviews', 'ipClearances', 'sourceRevisions', 'carryOvers', 'bcbaApprovals')->orderBy('code')->get();

        $languages = [];
        foreach (array_diff($allowed, [$fallback]) as $locale) {
            $row = ['locale' => $locale, 'current' => 0, 'history' => 0, 'history_stale' => 0, 'reviewers' => []];
            foreach (LanguageStatus::cases() as $s) {
                $row[$s->value] = 0;
            }
            foreach ($items as $item) {
                $records = $item->translations->where('locale', $locale)->sortByDesc('version')->values();
                if ($current = $records->first()) {
                    $row['current']++;
                    $row[$current->language_status->value]++;
                    if ($current->language_reviewer) {
                        $row['reviewers'][$current->language_reviewer.' '.$current->language_reviewed_on?->toDateString()] = true;
                    }
                }
                $row['history'] += max(0, $records->count() - 1);
                $row['history_stale'] += $records->slice(1)->filter->isStale()->count();
            }
            $row['reviewers'] = implode('; ', array_map('trim', array_keys($row['reviewers'])));
            $languages[] = $row;
        }

        return [
            'release_gate_open' => (bool) config('examprep.release_gate_open'),
            'released_items' => Item::where('status', ItemStatus::Released->value)->orderBy('code')->pluck('code')->all(),
            'locales' => [
                'in_use' => $inUse->all(),
                'unexpected' => $inUse->diff($allowed)->values()->all(),
            ],
            'counts' => [
                'items' => Item::count(),
                // All rows of item_translations: one en-US master text per item plus
                // every version of every translation. Split below so the totals add up.
                'language_records' => ItemTranslation::count(),
                'of_which_en_us_master_texts' => ItemTranslation::where('locale', config('examprep.fallback_locale'))->count(),
                'of_which_translations' => ItemTranslation::where('locale', '!=', config('examprep.fallback_locale'))->count(),
                'tasks' => Task::count(),
                'tasks_with_official_wording' => Task::whereNotNull('official_wording')->count(),
                'terminology_records' => TerminologyTerm::count(),
                'terminology_duplicates' => DB::table('terminology_terms')
                    ->select('dictionary_version', 'term_key', 'locale')
                    ->groupBy('dictionary_version', 'term_key', 'locale')->havingRaw('count(*) > 1')->get()->count(),
                'language_record_duplicates' => DB::table('item_translations')
                    ->select('item_id', 'locale', 'version')
                    ->groupBy('item_id', 'locale', 'version')->havingRaw('count(*) > 1')->get()->count(),
            ],
            'masters' => $items->map(fn (Item $i) => [
                'item' => $i->code,
                'master_version' => $i->master_version,
                'status' => $i->status->value,
                'ip_clearance' => $i->currentIpClearance()?->decision ?? 'pending',
                'key' => $i->getAttribute('key'),
                'fairness' => ($f = $i->currentFairnessReview())
                    ? "{$f->decision} (round {$f->round})".(($co = $i->fairnessCarryOver($f)) ? ", kept for master v{$co->to_master_version}: text unchanged, BCBA decision by {$co->decided_by}, {$co->decided_on->toDateString()}; signed form: ".($co->loadMissing('laterReference')->referenceText() ?? 'not cited').'; recorded by '.($co->recorded_by_name ?? $co->loadMissing('recorderNotes')->recordedByFromNotes() ?? 'no named person') : '')
                    : ($i->fairnessReviews->isEmpty() ? 'none' : 'needed: master changed'),
                'stale' => $i->currentTranslations()->filter->isStale()->keys()->join(', '),
            ])->all(),
            // English masters: text hash, lock note and source record history.
            'english' => $items->map(function (Item $i) use ($fallback) {
                $en = $i->translations->where('locale', $fallback)->sortByDesc('version')->first();
                $hash = $i->textSha256();
                $notes = (string) $en?->language_notes;
                preg_match('/sha256 ([0-9a-f]{12,64})/', $notes, $m);
                $last = $i->sourceRevisions->first();

                return [
                    'item' => $i->code,
                    'master_version' => $i->master_version,
                    'content_revision' => $i->version,
                    'text_sha256' => $hash,
                    'content_hash' => $i->content_hash,
                    'lock_note' => $notes === '' ? 'none' : (isset($m[1]) ? (str_starts_with((string) $hash, $m[1]) ? 'yes, hash matches text' : 'yes, hash DIFFERS from text') : 'yes, no hash in note'),
                    'bcba' => ($b = $i->bcbaApproval()) ? "approved {$b['approved_on']} ({$b['reference']}); "
                        .($b['explicit'] ? "decided by {$b['decided_by']}; recorded by {$b['recorded_by']}" : 'decided by: not recorded')
                        .($b['notes'] ? '; note: '.implode('; ', $b['notes']) : '') : ($i->reviewState()['bcba']),
                    'content_hash_matches_text' => hash_equals((string) $i->content_hash, app(ItemImporter::class)->recomputedHash($i)) ? 'yes' : 'NO',
                    'source_revisions' => $last ? $i->sourceRevisions->count()." (last: {$last->approved_on})" : '0',
                ];
            })->all(),
            'records' => $items->flatMap(fn (Item $i) => $i->currentTranslations()
                ->reject(fn ($t) => $t->locale === $fallback)
                ->map(fn ($t) => [
                    'item' => $i->code,
                    'locale' => $t->locale,
                    'version' => $t->version,
                    'text' => $t->isRationaleOnly() ? 'rationales only (Mirror Mode)'
                        : (in_array($t->locale, config('examprep.mirror_mode_locales', []), true) ? 'full; shown in Mirror Mode (question and options in English)' : 'full'),
                    'status' => $t->language_status->value,
                    'reviewer' => $t->language_reviewer,
                    'reviewed_on' => $t->language_reviewed_on?->toDateString(),
                    'earlier' => $i->translations->where('locale', $t->locale)->where('version', '<', $t->version)
                        ->sortBy('version')->map(fn ($o) => "v{$o->version} {$o->language_status->value}")->join(', '),
                ])->values())->all(),
            'keys' => $items->countBy(fn (Item $i) => $i->getAttribute('key'))->sortKeys()->all(),
            'languages' => $languages,
        ];
    }
}
