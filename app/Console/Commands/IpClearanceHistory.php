<?php

namespace App\Console\Commands;

use App\Models\IpClearance;
use Illuminate\Console\Command;

class IpClearanceHistory extends Command
{
    protected $signature = 'items:ip-history';

    protected $description = 'List every IP clearance entry of every item (valid and void) with who decided, who entered it and its correction notes, and the entry numbers that are not in the table. Read only.';

    public function handle(): int
    {
        $entries = IpClearance::with('item:id,code', 'recorderNotes', 'notes.recorderNotes')->orderBy('id')->get();

        $this->table(['Entry', 'Item', 'Decision', 'Decided by', 'Recorded by', 'Recorded (UTC)', 'Reference', 'Master version', 'State', 'Correction notes'], $entries->map(fn ($c) => [
            $c->id, $c->item?->code, $c->decision, $c->decided_by_name, $c->recordedByText(), $c->created_at?->utc()->format('Y-m-d H:i'), $c->reference, $c->master_version,
            $c->isVoid() ? "void ({$c->voided_by_name}, {$c->voided_at->utc()->format('Y-m-d')}): {$c->void_reason}" : 'valid',
            $c->notes->map(fn ($n) => "note {$n->id}: {$n->note} (written by {$n->written_by_name}, {$n->created_at->utc()->format('Y-m-d')}".($n->recorderNotes->isEmpty() ? '' : '; entered by '.$n->recordedByFromNotes()).')')->implode(' | ') ?: '-',
        ])->all());

        // Entry numbers are shared by all items. A missing number is an entry that was
        // deleted, or a number the database used for an insert that was rolled back.
        $missing = $entries->isEmpty() ? [] : array_values(array_diff(range(1, $entries->max('id')), $entries->pluck('id')->all()));
        $this->line($missing
            ? 'Numbers not in the table: '.implode(', ', $missing).' (deleted, or used by an insert that was rolled back; never a hidden decision).'
            : 'No missing numbers.');

        return self::SUCCESS;
    }
}
