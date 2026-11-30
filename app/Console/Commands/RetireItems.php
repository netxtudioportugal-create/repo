<?php

namespace App\Console\Commands;

use App\Enums\ItemStatus;
use App\Models\Item;
use App\Models\User;
use App\Services\ItemWorkflow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RetireItems extends Command
{
    protected $signature = 'items:retire
        {codes?* : Item codes to retire}
        {--prototypes : Retire every item of the prototype bank (database/data/items.json, A-01 to E-02)}
        {--by= : Email of the admin account that takes the decision}
        {--note= : Why the items are retired (required)}
        {--dry-run : Show what would change without writing}';

    protected $description = 'Retire items from any status, as an admin, in one transaction. Logged in each item\'s status history. Responses already given are kept.';

    public function handle(ItemWorkflow $workflow): int
    {
        $codes = collect($this->argument('codes'));
        if ($this->option('prototypes')) {
            $bank = json_decode(file_get_contents(config('examprep.items_file')), true, flags: JSON_THROW_ON_ERROR);
            $codes = $codes->merge(array_column($bank['masters'], 'item_code'));
        }
        $codes = $codes->unique()->values();

        if ($codes->isEmpty()) {
            $this->error('Give item codes or --prototypes.');

            return self::FAILURE;
        }

        $admin = User::where('email', $this->option('by'))->first();
        if (! $admin) {
            $this->error('Give the email of an admin account with --by=.');

            return self::FAILURE;
        }

        $items = Item::whereIn('code', $codes)->with('domain')->orderBy('code')->get()->keyBy('code');
        $missing = $codes->diff($items->keys());
        if ($missing->isNotEmpty()) {
            $this->error('Not found: '.$missing->join(', ').'. Nothing was changed.');

            return self::FAILURE;
        }

        $this->table(['Item', 'Domain', 'Status now', 'Responses on record'], $items->map(fn (Item $i) => [
            $i->code, $i->domain->code, $i->status->value, DB::table('responses')->where('item_id', $i->id)->count(),
        ])->values()->all());

        if ($this->option('dry-run')) {
            $this->warn('Dry run: nothing was written.');

            return self::SUCCESS;
        }

        $toRetire = $items->reject(fn (Item $i) => $i->status === ItemStatus::Retired);

        try {
            DB::transaction(fn () => $toRetire->each(fn (Item $i) => $workflow->retire($i, $admin, (string) $this->option('note'))));
        } catch (AuthorizationException|ValidationException $e) {
            $this->error('Nothing was changed. '.($e instanceof ValidationException ? implode(' ', $e->validator->errors()->all()) : $e->getMessage()));

            return self::FAILURE;
        }

        $this->info($toRetire->count().' item(s) retired by '.$admin->email.'. Released items now: '.(Item::where('status', ItemStatus::Released->value)->pluck('code')->join(', ') ?: 'none').'.');

        return self::SUCCESS;
    }
}
