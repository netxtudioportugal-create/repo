<?php

namespace App\Console\Commands;

use App\Models\BcbaApproval;
use App\Models\DecisionCarryOver;
use App\Models\IpClearance;
use App\Models\IpClearanceNote;
use App\Models\Item;
use App\Models\RecorderNote;
use App\Models\User;
use App\Services\ItemWorkflow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class AddRecorderNote extends Command
{
    protected $signature = 'records:recorded-by
        {kind : ip-entry, ip-note, carry-over or bcba-approval}
        {refs* : Numbers or ranges (1-11) as items:ip-history lists them; for carry-over, ids or item codes (every carry-over of the item recorded without a name); for bcba-approval, record ids}
        {--recorded-by= : Full name of the person who actually entered the records (required)}
        {--authorized-by= : Full name of the person who authorized it, e.g. who decided}
        {--note= : Optional note, e.g. the document that authorizes it}
        {--by= : Email of the admin account writing the note}
        {--additional : Add a note to records that already have one (on purpose only)}
        {--dry-run : Show the records without writing}';

    protected $description = 'Say who actually entered records made before "decided by" and "recorded by" were kept apart. The records are not changed; a recorder note is added next to them.';

    public function handle(ItemWorkflow $workflow): int
    {
        $kind = (string) $this->argument('kind');
        if (! isset(RecorderNote::SUBJECTS[$kind])) {
            $this->error('Kind must be one of: '.implode(', ', array_keys(RecorderNote::SUBJECTS)).'.');

            return self::FAILURE;
        }

        $ids = [];
        $codes = [];
        foreach ($this->argument('refs') as $ref) {
            if (preg_match('/^(\d+)-(\d+)$/', $ref, $m) && (int) $m[1] <= (int) $m[2]) {
                array_push($ids, ...range((int) $m[1], (int) $m[2]));
            } elseif (ctype_digit($ref)) {
                $ids[] = (int) $ref;
            } elseif ($kind === 'carry-over') {
                $codes[] = $ref;
            } else {
                $this->error("\"{$ref}\" is not a number or a range such as 1-11.");

                return self::FAILURE;
            }
        }
        $ids = array_values(array_unique($ids));

        $class = ['ip-entry' => IpClearance::class, 'ip-note' => IpClearanceNote::class, 'carry-over' => DecisionCarryOver::class, 'bcba-approval' => BcbaApproval::class][$kind];
        $records = $class::with('recorderNotes')->whereIn('id', $ids)->orderBy('id')->get();
        $missing = array_values(array_diff($ids, $records->pluck('id')->all()));
        if ($codes) {
            $items = Item::whereIn('code', $codes)->pluck('id', 'code');
            $missing = array_merge($missing, array_values(array_diff($codes, $items->keys()->all())));
            $records = $records->merge(DecisionCarryOver::with('recorderNotes')->whereIn('item_id', $items->values())->whereNull('recorded_by_name')->orderBy('id')->get())
                ->unique('id')->sortBy('id')->values();
        }
        if ($missing) {
            $this->error('Not found: '.implode(', ', $missing).'. Nothing was written.');

            return self::FAILURE;
        }
        if ($records->isEmpty()) {
            $this->error('No record to note. Nothing was written.');

            return self::FAILURE;
        }

        $codeOf = Item::whereIn('id', $records->map(fn ($r) => $r->getAttributes()['item_id'] ?? null)->filter()->unique())->pluck('code', 'id');
        $this->table(['Id', 'Record', 'Name on the record', 'Recorder notes already on it'], $records->map(fn ($r) => [
            $r->id, $this->describe($r, $codeOf->get($r->getAttributes()['item_id'] ?? 0)), $this->nameOn($r), $r->recorderNotes->count(),
        ])->all());

        $admin = User::where('email', $this->option('by'))->first();
        if (! $admin) {
            $this->error('Give the email of an admin account with --by=.');

            return self::FAILURE;
        }

        $authorized = $this->option('authorized-by') ? " (authorized by {$this->option('authorized-by')})" : '';
        $this->line("Recorder note: entered by {$this->option('recorded-by')}{$authorized}; written by {$admin->name}.");
        if ($this->option('dry-run')) {
            $this->warn("Dry run: {$records->count()} record(s) would get this recorder note. Nothing was written.");

            return self::SUCCESS;
        }

        try {
            $added = $workflow->addRecorderNotes($records, $admin, (string) $this->option('recorded-by'), $this->option('authorized-by'), $this->option('note'), (bool) $this->option('additional'));
        } catch (AuthorizationException|ValidationException $e) {
            $this->error('Nothing was written. '.($e instanceof ValidationException ? implode(' ', $e->validator->errors()->all()) : $e->getMessage()));

            return self::FAILURE;
        }

        $skipped = $records->count() - $added;
        $this->info("Recorder note added to {$added} record(s).".($skipped ? " {$skipped} already had it and were left as they are." : '').' The records themselves were not changed.');

        return self::SUCCESS;
    }

    private function describe($r, ?string $code): string
    {
        return match (true) {
            $r instanceof IpClearance => "IP entry on {$code}: {$r->decision}, {$r->reference}",
            $r instanceof IpClearanceNote => "Correction note on IP entry {$r->ip_clearance_id}: ".mb_strimwidth($r->note, 0, 60, '...'),
            $r instanceof BcbaApproval => "BCBA approval of {$code} {$r->english_version}: {$r->reference}, recorded ".$r->created_at?->utc()->format('Y-m-d H:i:s').' UTC',
            default => "Carry-over ({$r->kind}) on {$code}, master v{$r->to_master_version}",
        };
    }

    private function nameOn($r): string
    {
        return match (true) {
            $r instanceof IpClearance => "decided by {$r->decided_by_name}".($r->recorded_by_name ? ", recorded by {$r->recorded_by_name}" : ''),
            $r instanceof IpClearanceNote => "written by {$r->written_by_name}",
            $r instanceof BcbaApproval => "decided by {$r->decided_by}, recorded by {$r->recorded_by_name}",
            default => "decided by {$r->decided_by}, recorded by ".($r->recorded_by_name ?? 'no named person'),
        };
    }
}
