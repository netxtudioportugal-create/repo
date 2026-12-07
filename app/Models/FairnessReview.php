<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One fairness decision on one item, in one review round, as signed by the reviewer. */
class FairnessReview extends Model
{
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
        'item_id', 'round', 'english_version', 'fingerprint', 'checks', 'decision', 'note',
        'reviewer', 'reviewed_on', 'independence_confirmed', 'packet', 'recorded_from',
    ];

    protected function casts(): array
    {
        return ['checks' => 'array', 'reviewed_on' => 'date', 'independence_confirmed' => 'boolean', 'round' => 'integer'];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }
}
