<?php

namespace App\Console\Commands;

use App\Models\IpClearance;
use App\Models\User;
use App\Services\ItemWorkflow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class NoteIpClearance extends Command
{
    protected $signature = 'items:ip-clearance-note
        {entries* : Entry numbers, as items:ip-history lists them (e.g. 1 2 3, or 1-11)}
        {--by= : Email of the account writing the note (admin, ip_clearance or bcba_ip_reviewer)}
        {--note= : The correction note (required)}
        {--dry-run : Show the entries without writing}';

    protected $description = 'Add a correction note to IP clearance entries. The entries are not changed: decision, "By" name and void reason stay as recorded.';

    public function handle(ItemWorkflow $workflow): int
    {
        $ids = [];
        foreach ($this->argument('entries') as $arg) {
            if (preg_match('/^(\d+)-(\d+)$/', $arg, $m) && (int) $m[1] <= (int) $m[2]) {
                array_push($ids, ...range((int) $m[1], (int) $m[2]));
            } elseif (ctype_digit($arg)) {
                $ids[] = (int) $arg;
            } else {
                $this->error("\"{$arg}\" is not an entry number or a range such as 1-11.");

                return self::FAILURE;
            }
        }
        $ids = array_values(array_unique($ids));

        $entries = IpClearance::with('item:id,code', 'notes')->whereIn('id', $ids)->orderBy('id')->get();
        $missing = array_values(array_diff($ids, $entries->pluck('id')->all()));
        if ($missing) {
            $this->error('No IP clearance entry with number '.implode(', ', $missing).'. Nothing was written.');

            return self::FAILURE;
        }

        $this->table(['Entry', 'Item', 'Decision', 'Decided by', 'State', 'Notes already on it'], $entries->map(fn ($c) => [
            $c->id, $c->item?->code, $c->decision, $c->decided_by_name,
            $c->isVoid() ? "void ({$c->voided_by_name}): {$c->void_reason}" : 'valid',
            $c->notes->count(),
        ])->all());

        $admin = User::where('email', $this->option('by'))->first();
        if (! $admin) {
            $this->error('Give the email of an account with IP permission (admin, ip_clearance or bcba_ip_reviewer) with --by=.');

            return self::FAILURE;
        }

        $note = trim((string) $this->option('note'));
        $this->line("Note: \"{$note}\", written by {$admin->name}.");
        if ($this->option('dry-run')) {
            $this->warn('Dry run: '.$entries->count().' entr'.($entries->count() === 1 ? 'y' : 'ies').' would get this note. Nothing was written.');

            return self::SUCCESS;
        }

        try {
            $added = $workflow->noteIpClearances($entries, $admin, $note);
        } catch (AuthorizationException|ValidationException $e) {
            $this->error('Nothing was written. '.($e instanceof ValidationException ? implode(' ', $e->validator->errors()->all()) : $e->getMessage()));

            return self::FAILURE;
        }

        $skipped = $entries->count() - $added;
        $this->info("Note added to {$added} entr".($added === 1 ? 'y' : 'ies').'.'.($skipped ? " {$skipped} already had this exact note and were left as they are." : '').' The entries themselves were not changed.');

        return self::SUCCESS;
    }
}
