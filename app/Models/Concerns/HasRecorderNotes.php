<?php

namespace App\Models\Concerns;

use App\Models\RecorderNote;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Records entered before "decided by" and "recorded by" were kept apart can carry recorder notes. */
trait HasRecorderNotes
{
    public function recorderNotes(): HasMany
    {
        return $this->hasMany(RecorderNote::class, 'subject_id')->where('subject_table', $this->getTable())->orderBy('id');
    }

    /** Who entered the record, as the later recorder notes say; null when none. Needs recorderNotes loaded. */
    public function recordedByFromNotes(): ?string
    {
        return $this->recorderNotes->isEmpty() ? null : $this->recorderNotes->map->describe()->implode('; ');
    }
}
