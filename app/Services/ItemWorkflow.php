<?php

namespace App\Services;

use App\Enums\ItemStatus;
use App\Models\Item;
use App\Models\ItemStatusChange;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Moves items through the release gates, one logged step at a time. */
class ItemWorkflow
{
    public function advance(Item $item, User $by, ?string $note = null): Item
    {
        $step = $item->status->forward();
        if ($step === null) {
            throw ValidationException::withMessages(['status' => 'This item has no further step.']);
        }

        [$to, $role] = $step;

        if (! $by->hasRole($role)) {
            throw new AuthorizationException("Only {$role} can take this step.");
        }

        if ($to === ItemStatus::Released && ! config('examprep.release_gate_open')) {
            throw ValidationException::withMessages([
                'status' => 'Release is closed until Gate 0 authorizes it (EXAMPREP_RELEASE_GATE_OPEN).',
            ]);
        }

        return $this->move($item, $to, $by, $note);
    }

    public function returnToDraft(Item $item, User $by, string $note): Item
    {
        if ($by->isReadOnly()) {
            throw new AuthorizationException('Read-only access.');
        }

        if (! $item->status->canReturnToDraft()) {
            throw ValidationException::withMessages(['status' => 'This item cannot be returned to draft.']);
        }

        if (trim($note) === '') {
            throw ValidationException::withMessages(['note' => 'Say what needs to change.']);
        }

        return $this->move($item, ItemStatus::Draft, $by, $note);
    }

    /**
     * Takes an item out of use from any status (for example prototype items
     * replaced by batch content). Admin only, with a note. Retired items are
     * never shown to candidates or in the staff test view, and an import
     * never brings them back. Responses already given stay on record.
     */
    public function retire(Item $item, User $by, string $note): Item
    {
        if ($by->isReadOnly() || ! $by->hasRole('admin')) {
            throw new AuthorizationException('Only admin can retire an item.');
        }

        if ($item->status === ItemStatus::Retired) {
            throw ValidationException::withMessages(['status' => 'This item is already retired.']);
        }

        if (trim($note) === '') {
            throw ValidationException::withMessages(['note' => 'Say why the item is retired.']);
        }

        return $this->move($item, ItemStatus::Retired, $by, $note);
    }

    private function move(Item $item, ItemStatus $to, User $by, ?string $note): Item
    {
        return DB::transaction(function () use ($item, $to, $by, $note) {
            $from = $item->status;
            $item->update(['status' => $to]);

            ItemStatusChange::create([
                'item_id' => $item->id,
                'user_id' => $by->id,
                'item_version' => $item->version,
                'from_status' => $from->value,
                'to_status' => $to->value,
                'note' => $note,
            ]);

            return $item;
        });
    }
}
