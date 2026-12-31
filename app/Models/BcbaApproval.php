<?php

namespace App\Models;

use App\Models\Concerns\HasRecorderNotes;
use App\Models\Concerns\ServerRecordTimes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One BCBA content approval of an English text, from the signed form: who
 * decided (as on the form) and who recorded it. Covers the text with that
 * text_sha256. Never changed or deleted once written (also in the database).
 */
class BcbaApproval extends Model
{
    use HasRecorderNotes, ServerRecordTimes;

    public const UPDATED_AT = null;

    protected $fillable = [
        'item_id', 'english_version', 'text_sha256', 'full_record_v1', 'master_version', 'reference', 'signed_on',
        'decided_by', 'recorded_by', 'recorded_by_name', 'recorded_from',
    ];

    protected function casts(): array
    {
        return ['signed_on' => 'date', 'master_version' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $a) {
            if ($a->isDirty(array_diff($a->getFillable(), ['recorded_by']))) {
                throw new LogicException("BcbaApproval {$a->getKey()}: an approval record cannot be changed.");
            }
        });
        static::deleting(fn (self $a) => throw new LogicException("BcbaApproval {$a->getKey()}: an approval record cannot be deleted."));
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }
}
