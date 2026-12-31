<?php

namespace App\Models;

use App\Models\Concerns\ServerRecordTimes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One dated revision of a source-record field (authority_source,
 * authority_version, source_checked_on). Never changed once written.
 */
class ItemSourceRevision extends Model
{
    use ServerRecordTimes;

    public const UPDATED_AT = null;

    /** Source-record fields that are not part of the text or of content_hash. */
    public const FIELDS = ['authority_source', 'authority_version', 'source_checked_on'];

    protected $fillable = [
        'item_id', 'field', 'old_value', 'new_value', 'approved_in', 'approved_on',
        'master_version', 'item_version', 'content_hash', 'recorded_from',
    ];

    protected function casts(): array
    {
        return ['master_version' => 'integer', 'item_version' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A source record revision is never changed once written.'));
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }
}
