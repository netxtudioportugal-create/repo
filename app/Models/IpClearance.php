<?php

namespace App\Models;

use App\Models\Concerns\ServerRecordTimes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One IP clearance decision by an admin, on one master of one item. Never changed once written. */
class IpClearance extends Model
{
    use ServerRecordTimes;

    public const UPDATED_AT = null;

    /** voided_at is a record time too: set by the server, once (ServerRecordTimes). */
    protected array $recordTimeColumns = ['voided_at'];

    public const DECISIONS = ['cleared', 'not_cleared'];

    protected $fillable = [
        'item_id', 'master_version', 'item_version', 'content_hash', 'decision', 'reference', 'note', 'decided_by', 'decided_by_name',
        'voided_by', 'voided_by_name', 'void_reason',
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

    /** Correction notes: they explain the entry and never change it. */
    public function notes(): HasMany
    {
        return $this->hasMany(IpClearanceNote::class)->orderBy('id');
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
