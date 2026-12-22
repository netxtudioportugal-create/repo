<?php

namespace App\Console\Commands;

use App\Models\Item;
use App\Models\User;
use App\Services\ItemWorkflow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RecordIpClearance extends Command
{
    protected $signature = 'items:ip-clearance
        {codes* : Item codes}
        {--by= : Email of the account that enters the decision (admin, ip_clearance or bcba_ip_reviewer)}
        {--decided-by= : Full name of who took the decision, as on the signed document (default: the account\'s name)}
        {--decision=cleared : cleared or not_cleared}
        {--reference= : Document or record the decision rests on (required)}
        {--note= : Optional note}
        {--dry-run : Show the items without writing}';

    protected $description = 'Record an IP clearance decision (who decided and who entered it, kept apart) on the current master of each item, in one transaction. Does not change status.';

    public function handle(ItemWorkflow $workflow): int
    {
        $codes = collect($this->argument('codes'))->unique()->values();
        $admin = User::where('email', $this->option('by'))->first();
        if (! $admin) {
            $this->error('Give the email of an account with IP permission (admin, ip_clearance or bcba_ip_reviewer) with --by=.');

            return self::FAILURE;
        }

        $items = Item::whereIn('code', $codes)->with('ipClearances')->orderBy('code')->get()->keyBy('code');
        $missing = $codes->diff($items->keys());
        if ($missing->isNotEmpty()) {
            $this->error('Not found: '.$missing->join(', ').'. Nothing was changed.');

            return self::FAILURE;
        }

        $this->table(['Item', 'master_version', 'Revision', 'Status', 'IP clearance now'], $items->map(fn (Item $i) => [
            $i->code, $i->master_version, $i->version, $i->status->value, $i->currentIpClearance()?->decision ?? 'pending',
        ])->values()->all());

        if ($this->option('dry-run')) {
            $this->warn('Dry run: nothing was written.');

            return self::SUCCESS;
        }

        try {
            DB::transaction(fn () => $items->each(fn (Item $i) => $workflow->recordIpClearance(
                $i, $admin, (string) $this->option('decision'), (string) $this->option('reference'), $this->option('note'), $this->option('decided-by'),
            )));
        } catch (AuthorizationException|ValidationException $e) {
            $this->error('Nothing was changed. '.($e instanceof ValidationException ? implode(' ', $e->validator->errors()->all()) : $e->getMessage()));

            return self::FAILURE;
        }

        $this->info($items->count()." item(s): IP clearance {$this->option('decision')} on the current master, decided by ".($this->option('decided-by') ?: $admin->name).", recorded by {$admin->name} ({$admin->email}).");

        return self::SUCCESS;
    }
}
