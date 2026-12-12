<?php

namespace App\Models\Concerns;

use LogicException;

/**
 * Record times (created_at, and voided_at where a record can be voided) are set
 * by the server, in UTC, when the row is written, and cannot be edited after.
 *
 * - On create, created_at is always the server's time; a value passed in is replaced.
 * - created_at never changes once saved.
 * - voided_at is set by the server when the record is voided, once; after that
 *   the void (time, who, reason) is final.
 *
 * A date someone signed (on a PDF, a packet) is a separate, named field
 * (fairness reviewed_on, language_reviewed_on) and never replaces a record time.
 */
trait ServerRecordTimes
{
    public static function bootServerRecordTimes(): void
    {
        static::creating(function ($model) {
            $model->setAttribute('created_at', $model->freshTimestamp());
            if ($model->hasVoidTime()) {
                $model->setAttribute('voided_at', null);
            }
        });

        static::updating(function ($model) {
            if ($model->isDirty('created_at')) {
                throw new LogicException(class_basename($model)." {$model->getKey()}: the record time cannot be changed.");
            }
            if (! $model->hasVoidTime()) {
                return;
            }
            if ($model->getOriginal('voided_at') !== null) {
                if ($model->isDirty()) {
                    throw new LogicException(class_basename($model)." {$model->getKey()}: the void is final and cannot be changed.");
                }

                return;
            }
            if ($model->isDirty('voided_at')) {
                $model->setAttribute('voided_at', $model->freshTimestamp());
            }
        });
    }

    protected function hasVoidTime(): bool
    {
        return in_array('voided_at', $this->recordTimeColumns ?? [], true);
    }
}
