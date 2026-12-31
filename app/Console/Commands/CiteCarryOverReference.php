<?php

namespace App\Console\Commands;

use App\Models\DecisionCarryOver;
use App\Models\Item;
use App\Models\User;
use App\Services\ItemWorkflow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class CiteCarryOverReference extends Command
{
    protected $signature = 'items:carry-over-reference
        {refs* : Carry-over ids, or item codes (every carry-over of the item that has no signed form on the row)}
        {--reference= : The signed form: file name, where it is kept, date (required)}
        {--by= : Email of the admin account writing the citation}
        {--dry-run : Show the carry-overs without writing}';

    protected $description = 'Cite the signed form for carry-overs written before carry-overs kept a reference. The carry-over rows are not changed; one citation per carry-over, final.';

    public function handle(ItemWorkflow $workflow): int
    {
        $ids = array_map('intval', array_filter($this->argument('refs'), 'ctype_digit'));
        $codes = array_values(array_filter($this->argument('refs'), fn ($r) => ! ctype_digit($r)));
        $items = Item::whereIn('code', $codes)->pluck('id', 'code');
        $missingCodes = array_values(array_diff($codes, $items->keys()->all()));

        $carryOvers = DecisionCarryOver::with('laterReference')
            ->where(fn ($q) => $q->whereIn('id', $ids)->orWhere(fn ($q) => $q->whereIn('item_id', $items->values())->whereNull('reference')))
            ->orderBy('id')->get();
        $missingIds = array_values(array_diff($ids, $carryOvers->pluck('id')->all()));
        if ($missingCodes || $missingIds) {
            $this->error('Not found: '.implode(', ', array_merge($missingCodes, $missingIds)).'. Nothing was written.');

            return self::FAILURE;
        }
        if ($carryOvers->isEmpty()) {
            $this->error('No carry-over without a signed form on those items. Nothing was written.');

            return self::FAILURE;
        }

        $codeOf = Item::whereIn('id', $carryOvers->pluck('item_id')->unique())->pluck('code', 'id');
        $this->table(['Carry-over', 'Item', 'Kind', 'Master', 'Decided', 'Signed form now'], $carryOvers->map(fn (DecisionCarryOver $c) => [
            $c->id, $codeOf[$c->item_id] ?? '?', $c->kind, "v{$c->from_master_version} -> v{$c->to_master_version}",
            "{$c->decided_by}, {$c->decided_on->toDateString()}", $c->referenceText() ?? 'none',
        ])->all());

        $admin = User::where('email', $this->option('by'))->first();
        if (! $admin) {
            $this->error('Give the email of an admin account with --by=.');

            return self::FAILURE;
        }

        $this->line('Signed form to cite: '.trim((string) $this->option('reference')).". Written by {$admin->name}.");
        if ($this->option('dry-run')) {
            $this->warn("Dry run: {$carryOvers->count()} carry-over(s) would get this citation. Nothing was written.");

            return self::SUCCESS;
        }

        try {
            $added = $workflow->citeCarryOverReferences($carryOvers, $admin, (string) $this->option('reference'));
        } catch (AuthorizationException|ValidationException $e) {
            $this->error('Nothing was written. '.($e instanceof ValidationException ? implode(' ', $e->validator->errors()->all()) : $e->getMessage()));

            return self::FAILURE;
        }

        $this->info("Signed form cited for {$added} carry-over(s). The carry-over rows themselves were not changed.");

        return self::SUCCESS;
    }
}
