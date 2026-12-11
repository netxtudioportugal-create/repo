<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One IP clearance decision by an admin, on one master of one item. Never changed once written. */
class IpClearance extends Model
{
    public const UPDATED_AT = null;

    public const DECISIONS = ['cleared', 'not_cleared'];

    protected $fillable = [
        'item_id', 'master_version', 'item_version', 'content_hash', 'decision', 'reference', 'note', 'decided_by', 'decided_by_name',
        'voided_at', 'voided_by', 'voided_by_name', 'void_reason',
    ];

    protected function casts(): array
    {
        return ['master_version' => 'integer', 'item_version' => 'integer', 'voided_at' => 'datetime'];
    }

    /** A voided entry was recorded in error: kept as history, never a decision. */
    public function isVoid(): bool
    {
        return $this->voided_at !== null;
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /** True while the decision was taken on the item's current master and is not void. */
    public function coversCurrentMaster(Item $item): bool
    {
        return ! $this->isVoid()
            && $this->master_version === $item->master_version
            && $this->item_version === $item->version
            && hash_equals($this->content_hash, (string) $item->content_hash);
    }
}
