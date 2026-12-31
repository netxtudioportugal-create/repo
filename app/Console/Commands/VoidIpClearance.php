<?php

namespace App\Console\Commands;

use App\Models\Item;
use App\Models\User;
use App\Services\ItemWorkflow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class VoidIpClearance extends Command
{
    protected $signature = 'items:ip-clearance-void
        {code : Item code}
        {--entry= : Id of the entry to void (required when the item has more than one valid entry)}
        {--by= : Email of the account (admin, ip_clearance or bcba_ip_reviewer)}
        {--reason= : Why the entry is void (required)}
        {--dry-run : Show the entries without writing}';

    protected $description = 'Void an IP clearance entry recorded in error. The entry stays in the history; the item goes back to its latest valid decision, or pending.';

    public function handle(ItemWorkflow $workflow): int
    {
        $item = Item::where('code', $this->argument('code'))->with('ipClearances')->first();
        if (! $item) {
            $this->error('Item not found.');

            return self::FAILURE;
        }

        $this->table(['Entry', 'Decision', 'Decided by', 'Recorded', 'Reference', 'Master version', 'State'], $item->ipClearances->map(fn ($c) => [
            $c->id, $c->decision, $c->decided_by_name, $c->created_at?->format('Y-m-d H:i'), $c->reference, $c->master_version,
            $c->isVoid() ? "void ({$c->voided_by_name}, {$c->voided_at->format('Y-m-d')})" : 'valid',
        ])->all());

        $valid = $item->ipClearances->reject->isVoid();
        $entry = $this->option('entry') ? $valid->firstWhere('id', (int) $this->option('entry')) : ($valid->count() === 1 ? $valid->first() : null);
        if (! $entry) {
            $this->error($this->option('entry') ? 'No valid entry with that id on this item.' : 'Give --entry=<id>: the item has '.$valid->count().' valid entries.');

            return self::FAILURE;
        }

        $admin = User::where('email', $this->option('by'))->first();
        if (! $admin) {
            $this->error('Give the email of an account with IP permission (admin, ip_clearance or bcba_ip_reviewer) with --by=.');

            return self::FAILURE;
        }

        if ($this->option('dry-run')) {
            $this->warn("Dry run: entry {$entry->id} would be voided. Nothing was written.");

            return self::SUCCESS;
        }

        try {
            $workflow->voidIpClearance($entry, $admin, (string) $this->option('reason'));
        } catch (AuthorizationException|ValidationException $e) {
            $this->error('Nothing was changed. '.($e instanceof ValidationException ? implode(' ', $e->validator->errors()->all()) : $e->getMessage()));

            return self::FAILURE;
        }

        $item->refresh()->load('ipClearances');
        $this->info("Entry {$entry->id} voided by {$admin->email}. {$item->code} IP clearance now: ".($item->currentIpClearance()?->decision ?? 'pending').'.');

        return self::SUCCESS;
    }
}
