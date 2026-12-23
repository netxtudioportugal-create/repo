<?php

namespace App\Models;

use App\Models\Concerns\ServerRecordTimes;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Says who actually entered a record that was entered before "decided by" and
 * "recorded by" were kept apart, and who authorized it. The record itself is
 * never changed. Never changed or deleted once written (also in the database).
 */
class RecorderNote extends Model
{
    use ServerRecordTimes;

    public const UPDATED_AT = null;

    /** Records a recorder note can be about, by table, with the name used on the command line. */
    public const SUBJECTS = [
        'ip-entry' => 'ip_clearances',
        'ip-note' => 'ip_clearance_notes',
        'carry-over' => 'decision_carry_overs',
        'bcba-approval' => 'bcba_approvals',
    ];

    protected $fillable = ['subject_table', 'subject_id', 'recorded_by_name', 'authorized_by_name', 'note', 'written_by', 'written_by_name'];

    protected static function booted(): void
    {
        static::updating(function (self $note) {
            if ($note->isDirty(['subject_table', 'subject_id', 'recorded_by_name', 'authorized_by_name', 'note', 'written_by_name'])) {
                throw new LogicException("RecorderNote {$note->getKey()}: a recorder note cannot be changed.");
            }
        });
        static::deleting(function (self $note) {
            throw new LogicException("RecorderNote {$note->getKey()}: a recorder note cannot be deleted.");
        });
    }

    /** e.g. "Rômulo Oliveira (authorized by Americo Silva), per note by Rômulo Oliveira, 2026-12-19" */
    public function describe(): string
    {
        return $this->recorded_by_name
            .($this->authorized_by_name ? " (authorized by {$this->authorized_by_name})" : '')
            .", per note by {$this->written_by_name}, ".$this->created_at?->utc()->format('Y-m-d')
            .($this->note ? ": {$this->note}" : '');
    }
}
