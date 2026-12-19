<?php

namespace App\Models;

use App\Models\Concerns\HasRecorderNotes;
use App\Models\Concerns\ServerRecordTimes;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** A decision kept, on a BCBA decision, for a new master with unchanged candidate text. Never changed. */
class DecisionCarryOver extends Model
{
    use HasRecorderNotes, ServerRecordTimes;

    public const UPDATED_AT = null;

    protected $fillable = [
        'item_id', 'kind', 'source_id', 'from_master_version', 'from_item_version', 'from_content_hash',
        'to_master_version', 'to_item_version', 'to_content_hash', 'text_sha256', 'basis', 'reference', 'decided_by', 'decided_on', 'recorded_by', 'recorded_by_name', 'recorded_from',
    ];

    protected function casts(): array
    {
        return [
            'from_master_version' => 'integer', 'from_item_version' => 'integer',
            'to_master_version' => 'integer', 'to_item_version' => 'integer', 'decided_on' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A carry-over record is never changed once written.'));
    }

    /** True while it covers the item's current master. */
    public function coversCurrentMaster(Item $item): bool
    {
        return $this->to_master_version === $item->master_version
            && $this->to_item_version === $item->version
            && hash_equals($this->to_content_hash, (string) $item->content_hash);
    }
}
