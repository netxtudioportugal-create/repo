<?php

namespace App\Services;

use App\Enums\ItemStatus;
use App\Enums\StaffRole;
use App\Models\CarryOverReference;
use App\Models\DecisionCarryOver;
use App\Models\IpClearance;
use App\Models\Item;
use App\Models\ItemStatusChange;
use App\Models\RecorderNote;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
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

        if ($to === ItemStatus::Released && $blockers = $item->releaseBlockers()) {
            throw ValidationException::withMessages(['status' => 'Cannot release yet. '.implode(' ', $blockers)]);
        }

        return $this->move($item, $to, $by, $note);
    }

    public function returnToDraft(Item $item, User $by, string $note): Item
    {
        if ($by->isReadOnly()) {
            throw new AuthorizationException('Read-only access.');
        }
        if (! $by->takesReviewSteps()) {
            throw new AuthorizationException('An IP clearance account does not take review steps.');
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

    /**
     * Records an IP clearance decision on the item's current master, with the
     * reference of the document the decision rests on. Admin, ip_clearance or bcba_ip_reviewer. Who decided
     * ($decidedBy, e.g. Americo Silva with the signed document; by default the
     * account's own name) and who entered it (the account $by) are kept
     * apart. It does not change the item's status.
     */
    public function recordIpClearance(Item $item, User $by, string $decision, string $reference, ?string $note = null, ?string $decidedBy = null): IpClearance
    {
        if ($by->isReadOnly() || ! $by->hasRole(StaffRole::IP_CLEARANCE)) {
            throw new AuthorizationException('Only an account with IP permission (admin, ip_clearance or bcba_ip_reviewer) can record IP clearance.');
        }
        if (! config('examprep.ip_authorization_signed')) {
            throw ValidationException::withMessages(['authorization' => 'IP decisions are entered only after the IP Clearance Authorization is signed (EXAMPREP_IP_AUTHORIZATION_SIGNED). Nothing was recorded.']);
        }
        if (! $by->hasPersonalName()) {
            throw ValidationException::withMessages(['name' => "The entry is recorded under the account name, and \"{$by->name}\" does not identify a person. Set your full name first (php artisan staff:name)."]);
        }
        $decider = trim($decidedBy ?? $by->name);
        if (! User::isPersonalName($decider)) {
            throw ValidationException::withMessages(['decided_by' => "\"{$decider}\" does not identify a person. Give the full name of who took the decision, as on the signed document."]);
        }
        if (! in_array($decision, IpClearance::DECISIONS, true)) {
            throw ValidationException::withMessages(['decision' => 'Decision must be cleared or not_cleared.']);
        }
        if (trim($reference) === '') {
            throw ValidationException::withMessages(['reference' => 'Give the document or record the decision rests on.']);
        }
        if ($item->status === ItemStatus::Retired) {
            throw ValidationException::withMessages(['status' => 'This item is retired.']);
        }

        return DB::transaction(function () use ($item, $by, $decision, $reference, $note, $decider) {
            $clearance = IpClearance::create([
                'item_id' => $item->id,
                'master_version' => $item->master_version,
                'item_version' => $item->version,
                'content_hash' => $item->content_hash,
                'decision' => $decision,
                'reference' => trim($reference),
                'note' => $note,
                'decided_by' => $decider === $by->name ? $by->id : User::where('name', $decider)->value('id'),
                'decided_by_name' => $decider,
                'recorded_by' => $by->id,
                'recorded_by_name' => $by->name,
            ]);
            $item->update(['ip_clearance' => $decision]);

            return $clearance;
        });
    }

    /**
     * Voids an IP clearance entry recorded in error. Admin, ip_clearance or bcba_ip_reviewer, with a reason.
     * The entry stays in the history; it is not a "not cleared" decision. The
     * item's IP clearance goes back to its latest valid decision on the current
     * master, or to pending when there is none.
     */
    public function voidIpClearance(IpClearance $entry, User $by, string $reason): IpClearance
    {
        if ($by->isReadOnly() || ! $by->hasRole(StaffRole::IP_CLEARANCE)) {
            throw new AuthorizationException('Only an account with IP permission (admin, ip_clearance or bcba_ip_reviewer) can void an IP clearance entry.');
        }
        if (! $by->hasPersonalName()) {
            throw ValidationException::withMessages(['name' => "The void is recorded under the account name, and \"{$by->name}\" does not identify a person. Set your full name first (php artisan staff:name)."]);
        }
        if ($entry->isVoid()) {
            throw ValidationException::withMessages(['entry' => 'This entry is already void.']);
        }
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'Say why the entry is void.']);
        }

        return DB::transaction(function () use ($entry, $by, $reason) {
            // voided_at is a server-only record time: never mass-assigned, set once.
            $entry->voided_at = now();
            $entry->update([
                'voided_by' => $by->id,
                'voided_by_name' => $by->name,
                'void_reason' => trim($reason),
            ]);

            $item = $entry->item()->first();
            $item->load('ipClearances');
            $item->update(['ip_clearance' => $item->currentIpClearance()?->decision ?? 'pending']);

            return $entry;
        });
    }

    /**
     * Adds a correction note to IP clearance entries, all or none. The entries
     * are not changed: decision, "By" name and void reason stay as recorded;
     * the note is kept next to them, under the writer's name. Admin, ip_clearance or bcba_ip_reviewer. Not
     * an IP decision, so it does not wait for the IP Clearance Authorization.
     * An entry that already has this exact note is left as it is.
     *
     * @param  iterable<IpClearance>  $entries
     * @return int the number of notes added
     */
    public function noteIpClearances(iterable $entries, User $by, string $note): int
    {
        if ($by->isReadOnly() || ! $by->hasRole(StaffRole::IP_CLEARANCE)) {
            throw new AuthorizationException('Only an account with IP permission (admin, ip_clearance or bcba_ip_reviewer) can add a note to an IP clearance entry.');
        }
        if (! $by->hasPersonalName()) {
            throw ValidationException::withMessages(['name' => "The note is recorded under the account name, and \"{$by->name}\" does not identify a person. Set your full name first (php artisan staff:name)."]);
        }
        $note = trim($note);
        if ($note === '') {
            throw ValidationException::withMessages(['note' => 'Write the note.']);
        }
        if (mb_strlen($note) > 1000) {
            throw ValidationException::withMessages(['note' => 'Keep the note under 1000 characters.']);
        }

        return DB::transaction(function () use ($entries, $by, $note) {
            $added = 0;
            foreach ($entries as $entry) {
                if ($entry->notes()->where('note', $note)->exists()) {
                    continue;
                }
                $entry->notes()->create(['note' => $note, 'written_by' => $by->id, 'written_by_name' => $by->name]);
                $added++;
            }

            return $added;
        });
    }

    /**
     * Adds a recorder note to records entered before "decided by" and "recorded
     * by" were kept apart: who actually entered each one and who authorized it.
     * The records are not changed. Admin with a person's name; all or none. A
     * record that already has the same recorder note is left as it is. A record
     * that already has a recorder note is refused unless $additional is true
     * (a second note is deliberate, never a repeated run).
     *
     * @param  iterable<Model>  $records
     * @return int the number of notes added
     */
    public function addRecorderNotes(iterable $records, User $by, string $recordedBy, ?string $authorizedBy = null, ?string $note = null, bool $additional = false): int
    {
        if ($by->isReadOnly() || ! $by->hasRole('admin')) {
            throw new AuthorizationException('Only admin can add a recorder note.');
        }
        if (! $by->hasPersonalName()) {
            throw ValidationException::withMessages(['name' => "The recorder note is recorded under the account name, and \"{$by->name}\" does not identify a person. Set your full name first (php artisan staff:name)."]);
        }
        $recordedBy = trim($recordedBy);
        $authorizedBy = trim((string) $authorizedBy) ?: null;
        $note = trim((string) $note) ?: null;
        if (! User::isPersonalName($recordedBy)) {
            throw ValidationException::withMessages(['recorded_by' => "\"{$recordedBy}\" does not identify a person. Give the full name of who entered the records."]);
        }
        if ($authorizedBy !== null && ! User::isPersonalName($authorizedBy)) {
            throw ValidationException::withMessages(['authorized_by' => "\"{$authorizedBy}\" does not identify a person. Give the full name of who authorized it."]);
        }
        if ($note !== null && mb_strlen($note) > 1000) {
            throw ValidationException::withMessages(['note' => 'Keep the note under 1000 characters.']);
        }

        return DB::transaction(function () use ($records, $by, $recordedBy, $authorizedBy, $note, $additional) {
            $added = 0;
            foreach ($records as $record) {
                if (! in_array($record->getTable(), RecorderNote::SUBJECTS, true)) {
                    throw new \InvalidArgumentException('A recorder note cannot be added to '.$record->getTable().'.');
                }
                $same = RecorderNote::where('subject_table', $record->getTable())->where('subject_id', $record->getKey())
                    ->where('recorded_by_name', $recordedBy)->where('authorized_by_name', $authorizedBy)->exists();
                if ($same) {
                    continue;
                }
                if (! $additional && RecorderNote::where('subject_table', $record->getTable())->where('subject_id', $record->getKey())->exists()) {
                    throw ValidationException::withMessages(['recorded_by' => "{$record->getTable()} {$record->getKey()} already has a recorder note. A second one is added only on purpose (--additional). Nothing was written."]);
                }
                RecorderNote::create([
                    'subject_table' => $record->getTable(), 'subject_id' => $record->getKey(),
                    'recorded_by_name' => $recordedBy, 'authorized_by_name' => $authorizedBy, 'note' => $note,
                    'written_by' => $by->id, 'written_by_name' => $by->name,
                ]);
                $added++;
            }

            return $added;
        });
    }

    /**
     * Cites the signed form for carry-overs written before carry-overs kept a
     * reference. The carry-over rows are not changed. Admin with a person's
     * name; one citation per carry-over; all or none. A carry-over that has its
     * own reference, or a citation already, is refused.
     *
     * @param  iterable<DecisionCarryOver>  $carryOvers
     */
    public function citeCarryOverReferences(iterable $carryOvers, User $by, string $reference): int
    {
        if ($by->isReadOnly() || ! $by->hasRole('admin')) {
            throw new AuthorizationException('Only admin can cite the signed form of a carry-over.');
        }
        if (! $by->hasPersonalName()) {
            throw ValidationException::withMessages(['name' => "The citation is recorded under the account name, and \"{$by->name}\" does not identify a person. Set your full name first (php artisan staff:name)."]);
        }
        $reference = trim($reference);
        if ($reference === '' || mb_strlen($reference) > 500) {
            throw ValidationException::withMessages(['reference' => 'Give the signed form (file name, where it is kept, date), under 500 characters.']);
        }

        return DB::transaction(function () use ($carryOvers, $by, $reference) {
            $added = 0;
            foreach ($carryOvers as $co) {
                if ($co->reference) {
                    throw ValidationException::withMessages(['reference' => "Carry-over {$co->id} already names its signed form on the row: {$co->reference}. Nothing was written."]);
                }
                if (CarryOverReference::where('decision_carry_over_id', $co->id)->exists()) {
                    throw ValidationException::withMessages(['reference' => "Carry-over {$co->id} already has a cited signed form. A citation is final. Nothing was written."]);
                }
                CarryOverReference::create(['decision_carry_over_id' => $co->id, 'reference' => $reference, 'written_by' => $by->id, 'written_by_name' => $by->name]);
                $added++;
            }

            return $added;
        });
    }

    private function move(Item $item, ItemStatus $to, User $by, ?string $note): Item
    {
        if (! $by->hasPersonalName()) {
            throw ValidationException::withMessages(['name' => "Status changes are recorded under the account name, and \"{$by->name}\" does not identify a person. Set your full name first (php artisan staff:name)."]);
        }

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
