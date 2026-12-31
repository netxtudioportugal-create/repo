<?php

namespace App\Models;

use App\Models\Concerns\ServerRecordTimes;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * The signed form cited later for a carry-over written before carry-overs kept
 * a reference. The carry-over row is not changed. One per carry-over; never
 * changed or deleted once written (also in the database).
 */
class CarryOverReference extends Model
{
    use ServerRecordTimes;

    public const UPDATED_AT = null;

    protected $fillable = ['decision_carry_over_id', 'reference', 'written_by', 'written_by_name'];

    protected static function booted(): void
    {
        static::updating(function (self $ref) {
            if ($ref->isDirty(['decision_carry_over_id', 'reference', 'written_by_name'])) {
                throw new LogicException("CarryOverReference {$ref->getKey()}: a citation cannot be changed.");
            }
        });
        static::deleting(function (self $ref) {
            throw new LogicException("CarryOverReference {$ref->getKey()}: a citation cannot be deleted.");
        });
    }
}
