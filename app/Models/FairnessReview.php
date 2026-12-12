<?php

namespace App\Models;

use App\Models\Concerns\ServerRecordTimes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One fairness decision on one item, in one review round, as signed by the reviewer. */
class FairnessReview extends Model
{
    use ServerRecordTimes;

    public const UPDATED_AT = null;

    public const CHECKS = [
        'length_and_form_do_not_cue_the_key' => 'Length and form do not cue the key',
        'every_distractor_is_plausible' => 'Every distractor is plausible',
        'people_and_cultural_context_are_fair' => 'People and cultural context are fair',
        'reading_load_is_fair' => 'Reading load is fair for non-native English speakers',
        'language_is_respectful' => 'Language is respectful',
        'only_one_defensible_answer' => 'Only one defensible answer',
    ];

    protected $fillable = [
        'item_id', 'master_version', 'item_version', 'content_hash', 'round', 'english_version', 'fingerprint', 'checks', 'decision', 'note',
        'reviewer', 'reviewed_on', 'independence_confirmed', 'packet', 'recorded_from',
    ];

    protected function casts(): array
    {
        return [
            'checks' => 'array', 'reviewed_on' => 'date', 'independence_confirmed' => 'boolean', 'round' => 'integer',
            'master_version' => 'integer', 'item_version' => 'integer',
        ];
    }

    /**
     * True while the decision was taken on the item's current master: same
     * master_version, content revision and content. A decision on an earlier
     * master never carries over to a new one.
     */
    public function coversCurrentMaster(Item $item): bool
    {
        return $this->master_version !== null
            && $this->master_version === $item->master_version
            && $this->item_version === $item->version
            && hash_equals((string) $this->content_hash, (string) $item->content_hash);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }
}
