<?php

namespace App\Models;

use App\Models\Concerns\HasRecorderNotes;
use App\Models\Concerns\ServerRecordTimes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One IP clearance decision on one master of one item: who decided it (decided_by_name) and who entered it (recorded_by_name). Never changed once written. */
class IpClearance extends Model
{
    use HasRecorderNotes, ServerRecordTimes;

    public const UPDATED_AT = null;

    /** voided_at is a record time too: set by the server, once (ServerRecordTimes). */
    protected array $recordTimeColumns = ['voided_at'];

    public const DECISIONS = ['cleared', 'not_cleared'];

    protected $fillable = [
        'item_id', 'master_version', 'item_version', 'content_hash', 'decision', 'reference', 'note', 'decided_by', 'decided_by_name',
        'voided_by', 'voided_by_name', 'void_reason', 'recorded_by', 'recorded_by_name',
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

    /**
     * Who entered the decision, kept apart from who decided (decided_by_name).
     * "Rômulo Oliveira (authorized by Americo Silva)" when someone else entered
     * it. For entries made before the two were kept apart, what the recorder
     * notes say, or that it was not kept. Needs recorderNotes loaded.
     */
    public function recordedByText(): string
    {
        if ($this->recorded_by_name !== null) {
            return $this->recorded_by_name === $this->decided_by_name
                ? $this->recorded_by_name
                : "{$this->recorded_by_name} (authorized by {$this->decided_by_name})";
        }

        return $this->recordedByFromNotes()
            ?? "not kept: entered before decided by and recorded by were kept apart, under the account name \"{$this->decided_by_name}\"";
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
