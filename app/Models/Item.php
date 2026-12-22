<?php

namespace App\Models;

use App\Enums\ItemStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

class Item extends Model
{
    /**
     * version: content revision, raised by the system whenever the master text
     * changes (sessions and responses point at it). master_version: declared by
     * the import file; language records made from an older one turn stale.
     */
    protected $fillable = [
        'code', 'domain_id', 'task_id', 'version', 'master_version', 'status', 'key', 'target_misconception',
        'source_ref', 'content_hash', 'key_concept', 'question_type', 'difficulty_author', 'authority_source',
        'authority_version', 'source_checked_on', 'is_rule_dependent', 'requires_reverification', 'cadence_months',
        'ip_clearance', 'source_review_hold', 'import_sequence',
    ];

    /** The key is never serialized. Grading reads it server-side only. */
    protected $hidden = ['key', 'content_hash'];

    protected function casts(): array
    {
        return [
            'status' => ItemStatus::class,
            'version' => 'integer',
            'master_version' => 'integer',
            'source_checked_on' => 'date',
            'is_rule_dependent' => 'boolean',
            'requires_reverification' => 'boolean',
            'source_review_hold' => 'boolean',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'code';
    }

    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function translations(): HasMany
    {
        return $this->hasMany(ItemTranslation::class);
    }

    public function versions(): HasMany
    {
        return $this->hasMany(ItemVersion::class)->orderByDesc('version');
    }

    public function fairnessReviews(): HasMany
    {
        return $this->hasMany(FairnessReview::class)->orderBy('round');
    }

    /**
     * The review state shown to staff: status, and where BCBA review, fairness
     * and IP clearance stand on the current master. Values are keys of
     * lang app.state.
     */
    public function reviewState(): array
    {
        $this->loadMissing('fairnessReviews', 'ipClearances', 'translations');
        $approval = null;

        return [
            'status' => $this->status->value,
            // BCBA review: done once the status flow is past it; otherwise approved when
            // the English row carries a signed BCBA record for this exact text.
            'bcba' => ! in_array($this->status, [ItemStatus::Draft, ItemStatus::BcbaReview], true)
                ? 'done'
                : (($approval = $this->bcbaApproval()) ? 'approve' : 'pending'),
            'bcba_reference' => $approval['reference'] ?? null,
            'bcba_approval' => $approval,
            'fairness' => $this->currentFairnessReview()?->decision ?? 'pending',
            'ip' => $this->currentIpClearance()?->decision ?? 'pending',
        ];
    }

    public function ipClearances(): HasMany
    {
        return $this->hasMany(IpClearance::class)->orderBy('id');
    }

    /** The latest IP clearance decision on this item's current master, or null if there is none. */
    public function currentIpClearance(): ?IpClearance
    {
        return $this->ipClearances->filter(fn (IpClearance $c) => $c->coversCurrentMaster($this))->last();
    }

    /**
     * What still stops this item from being released, apart from its status and
     * the release gate: empty when IP is cleared and fairness approved, both on
     * the current master.
     */
    public function releaseBlockers(): array
    {
        $this->loadMissing('ipClearances', 'fairnessReviews');
        $blockers = [];

        if ($this->currentIpClearance()?->decision !== 'cleared') {
            $blockers[] = 'IP clearance is not recorded as cleared on the current master.';
        }
        if ($this->currentFairnessReview()?->decision !== 'approve') {
            $blockers[] = 'No fairness approval on the current master.';
        }

        return $blockers;
    }

    /** The latest fairness decision taken on this item's current master, or null if it needs one. */
    public function currentFairnessReview(): ?FairnessReview
    {
        return $this->fairnessReviews->filter(fn (FairnessReview $f) => $f->coversCurrentMaster($this) || $this->fairnessCarryOver($f))->sortBy('round')->last();
    }

    public function carryOvers(): HasMany
    {
        return $this->hasMany(DecisionCarryOver::class)->orderBy('id');
    }

    /**
     * The carry-over that keeps this fairness decision for the current master
     * (unchanged text, BCBA decision), or null. Shown as such, never as a new decision.
     */
    public function fairnessCarryOver(FairnessReview $review): ?DecisionCarryOver
    {
        $this->loadMissing('carryOvers');

        return $this->carryOvers->first(fn (DecisionCarryOver $c) => $c->kind === 'fairness'
            && (int) $c->source_id === $review->id && $c->coversCurrentMaster($this));
    }

    /**
     * The signed BCBA content approval of the current English text, read from the
     * English row's lock note, e.g. "English master v1 APPROVED 2026-10-29 (BCBA
     * Review Record 2026-10-29, signed); ... content hash sha256 7a9cc212d109"
     * (Domains F and C) or "...; text_sha256 b301d6b7c920" (Domain D onward).
     * It counts only while the note names a signed record and the text hash it
     * quotes is the hash of the text in staging: when the text changes, the
     * approval no longer covers it. Null when there is none.
     *
     * @return array{label: string, approved_on: string, reference: string}|null
     */
    public function bcbaApprovals(): HasMany
    {
        return $this->hasMany(BcbaApproval::class)->orderBy('id');
    }

    public function bcbaApproval(): ?array
    {
        // A recorded approval of this exact text comes first: it names who decided and who recorded it.
        $this->loadMissing('bcbaApprovals.recorderNotes');
        $text = $this->textSha256();
        $all = $text ? $this->bcbaApprovals->filter(fn (BcbaApproval $a) => hash_equals($a->text_sha256, $text))->values() : collect();
        if ($a = $all->last()) {
            // Several signed records may approve the same text (e.g. a review record and a later proposal form).
            $records = $all->pluck('reference')->unique()->join(' and ');

            return ['label' => $a->english_version, 'approved_on' => $a->signed_on->toDateString(), 'reference' => "{$records}, signed {$a->signed_on->toDateString()}",
                'record' => $records, 'signed_both' => false, 'signed_on' => $a->signed_on->toDateString(), 'parsed' => true,
                'decided_by' => $a->decided_by, 'recorded_by' => $a->recorded_by_name, 'recorded_on' => $a->created_at?->utc()->toDateString(), 'explicit' => true,
                // Notes added later next to the records (e.g. a deviation and how it was settled); the records stay as written.
                'notes' => $all->flatMap(fn (BcbaApproval $x) => $x->recorderNotes->map(fn ($n) => ($n->note ?? $n->describe())." (note by {$n->written_by_name}, ".$n->created_at?->utc()->format('Y-m-d').')'))->unique()->values()->all()];
        }

        $en = $this->translations->where('locale', config('examprep.fallback_locale'))->sortByDesc('version')->first();
        $notes = (string) $en?->language_notes;

        if (! preg_match('/English master (v[\d.]+) (?:APPROVED|LOCKED) (\d{4}-\d{2}-\d{2}) \(([^()]*\bsigned\b[^()]*)\)/', $notes, $m)
            || ! preg_match('/(?:content hash sha256|text_sha256) ([0-9a-f]{12,64})\b/', $notes, $h)
            || ! str_starts_with((string) $this->textSha256(), $h[1])) {
            return null;
        }

        // The record name stays as written; "signed [date]" is said in the reader's language.
        preg_match('/^(.*?),\s*(both\s+)?signed(?:\s+(\d{4}-\d{2}-\d{2}))?$/', trim($m[3]), $r);

        return ['label' => $m[1], 'approved_on' => $m[2], 'reference' => $m[3],
            'record' => $r[1] ?? $m[3], 'signed_both' => ! empty($r[2]), 'signed_on' => $r[3] ?? null, 'parsed' => isset($r[1]),
            'decided_by' => null, 'recorded_by' => null, 'recorded_on' => null, 'explicit' => false, 'notes' => []];
    }

    /**
     * The master_version of a content revision: the current one for the current
     * revision, otherwise the one in that revision's snapshot (null if unknown).
     */
    public function masterVersionAt(int $revision): ?int
    {
        if ($revision === $this->version) {
            return $this->master_version;
        }
        $snapshot = $this->versions()->where('version', $revision)->value('snapshot');
        $snapshot = is_string($snapshot) ? json_decode($snapshot, true) : $snapshot;

        return isset($snapshot['master_version']) ? (int) $snapshot['master_version'] : null;
    }

    /** Dated revisions of the source record, newest first. */
    public function sourceRevisions(): HasMany
    {
        return $this->hasMany(ItemSourceRevision::class)->latest('id');
    }

    /**
     * SHA-256 (UTF-8) of the English stem, options A to D and rationales A to D,
     * one per line (the key rationale in the key's place). This is the "text
     * hash" or "content hash sha256" quoted in lock notes and sign-offs.
     */
    public function textSha256(): ?string
    {
        $en = $this->translations->where('locale', config('examprep.fallback_locale'))->sortByDesc('version')->first();
        if (! $en) {
            return null;
        }
        $key = $this->getAttribute('key');
        $rationale = fn (string $l) => $l === $key ? $en->rationale : ($en->option_rationales[$l] ?? '');

        return hash('sha256', implode("\n", [
            $en->stem,
            ...array_map(fn ($l) => $en->options[$l] ?? '', ['A', 'B', 'C', 'D']),
            ...array_map($rationale, ['A', 'B', 'C', 'D']),
        ]));
    }

    public function statusChanges(): HasMany
    {
        return $this->hasMany(ItemStatusChange::class)->latest('id');
    }

    /**
     * Candidates only ever see released items. Staff test view sees every
     * item that is not retired, each marked as a draft in the interface.
     */
    public function scopeAvailableTo(Builder $query, bool $staff): Builder
    {
        return $staff
            ? $query->where('status', '!=', ItemStatus::Retired->value)
            : $query->where('status', ItemStatus::Released->value);
    }

    /** Current language record per locale: the highest version. */
    public function currentTranslations(): Collection
    {
        return $this->translations->sortByDesc('version')->unique('locale')->keyBy('locale');
    }

    /**
     * Content for the locale, falling back to English. Second value: is it a
     * fallback? A stale language record is never shown: its labels and wording
     * may no longer match the master, so English is shown with the pending note.
     *
     * A rationale-only record (Mirror Mode) is shown as the English stem and
     * options with its own rationales; questionInEnglish is set on that text.
     * In the Mirror Mode locales (uk-UA, ru-UA) every record is shown that way,
     * even a full translation.
     */
    public function contentFor(string $locale): array
    {
        $current = $this->currentTranslations();
        $hit = $current->get($locale);
        $english = $current->get(config('examprep.fallback_locale'));

        if (! $hit || $hit->isStale()) {
            return [$english, true];
        }
        // Full translation, outside the Mirror Mode locales: shown as it is.
        if (! $hit->isRationaleOnly() && ! in_array($locale, config('examprep.mirror_mode_locales', []), true)) {
            return [$hit, false];
        }

        $text = (clone $hit)->forceFill(['stem' => $english?->stem, 'options' => $english?->options]);
        $text->questionInEnglish = true;

        return [$text, false];
    }
}
