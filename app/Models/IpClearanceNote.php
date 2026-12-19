<?php

namespace App\Models;

use App\Models\Concerns\HasRecorderNotes;
use App\Models\Concerns\ServerRecordTimes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * A correction note on an IP clearance entry. It explains the entry and never
 * changes it: the entry keeps its decision, "By" name and void reason as they
 * were recorded. Never changed or deleted once written (also in the database).
 */
class IpClearanceNote extends Model
{
    use HasRecorderNotes, ServerRecordTimes;

    public const UPDATED_AT = null;

    protected $fillable = ['ip_clearance_id', 'note', 'written_by', 'written_by_name'];

    protected static function booted(): void
    {
        static::updating(function (self $note) {
            if ($note->isDirty(['ip_clearance_id', 'note', 'written_by_name'])) {
                throw new LogicException("IpClearanceNote {$note->getKey()}: a correction note cannot be changed.");
            }
        });
        static::deleting(function (self $note) {
            throw new LogicException("IpClearanceNote {$note->getKey()}: a correction note cannot be deleted.");
        });
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(IpClearance::class, 'ip_clearance_id');
    }
}
