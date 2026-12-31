<?php

namespace App\Models;

use App\Models\Concerns\ServerRecordTimes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One deactivation or reactivation of a staff account: whose, why, by whom,
 * when. Never changed or deleted once written (also in the database).
 */
class StaffAccessChange extends Model
{
    use ServerRecordTimes;

    public const UPDATED_AT = null;

    public const DEACTIVATED = 'deactivated';

    public const REACTIVATED = 'reactivated';

    protected $fillable = ['user_id', 'user_email', 'user_name', 'action', 'reason', 'done_by', 'done_by_name'];

    protected static function booted(): void
    {
        static::updating(function (self $change) {
            if ($change->isDirty(['user_email', 'user_name', 'action', 'reason', 'done_by_name'])) {
                throw new LogicException("StaffAccessChange {$change->getKey()}: an access change cannot be changed.");
            }
        });
        static::deleting(function (self $change) {
            throw new LogicException("StaffAccessChange {$change->getKey()}: an access change cannot be deleted.");
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
