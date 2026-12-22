<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\StaffAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class DeactivateStaffUsers extends Command
{
    protected $signature = 'staff:deactivate
        {emails* : E-mails of the accounts}
        {--by= : E-mail of the active admin account doing it}
        {--reason= : Why access is removed (required)}
        {--dry-run : Show the accounts without changing anything}';

    protected $description = 'Remove access from staff accounts without deleting them or their history (all or none, logged)';

    public function handle(StaffAccess $access): int
    {
        $emails = array_values(array_unique($this->argument('emails')));
        $users = User::whereIn('email', $emails)->orderBy('id')->get();
        if ($missing = array_diff($emails, $users->pluck('email')->all())) {
            $this->error('No staff account: '.implode(', ', $missing).'. Nothing was changed.');

            return self::FAILURE;
        }
        $by = User::where('email', (string) $this->option('by'))->first();
        if (! $by) {
            $this->error('Give the e-mail of an active admin account with --by=.');

            return self::FAILURE;
        }

        $this->table(['E-mail', 'Name', 'Role', 'Now'], $users->map(fn (User $u) => [
            $u->email, $u->name, $u->role->value, $u->isActive() ? 'active: will be deactivated' : 'already deactivated: left as it is',
        ])->all());

        if ($this->option('dry-run')) {
            $this->line('Dry run: nothing was changed.');

            return self::SUCCESS;
        }

        try {
            $done = $access->deactivate($users, $by, (string) $this->option('reason'));
        } catch (AuthorizationException|ValidationException $e) {
            $this->error($e instanceof ValidationException ? implode(' ', $e->validator->errors()->all()) : $e->getMessage());

            return self::FAILURE;
        }

        $this->info(count($done).' account(s) deactivated by '.$by->name.($done ? ': '.implode(', ', $done) : '').'. The accounts and their history are kept.');

        return self::SUCCESS;
    }
}
