<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\StaffAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class ReactivateStaffUser extends Command
{
    protected $signature = 'staff:reactivate
        {email : E-mail of the account}
        {--by= : E-mail of the active admin account doing it}
        {--reason= : Why access is given back (required)}';

    protected $description = 'Give a deactivated staff account its access back (logged)';

    public function handle(StaffAccess $access): int
    {
        $user = User::where('email', $this->argument('email'))->first();
        $by = User::where('email', (string) $this->option('by'))->first();
        if (! $user || ! $by) {
            $this->error(! $user ? 'No staff account with that e-mail.' : 'Give the e-mail of an active admin account with --by=.');

            return self::FAILURE;
        }

        try {
            $access->reactivate($user, $by, (string) $this->option('reason'));
        } catch (AuthorizationException|ValidationException $e) {
            $this->error($e instanceof ValidationException ? implode(' ', $e->validator->errors()->all()) : $e->getMessage());

            return self::FAILURE;
        }

        $this->info("{$user->email} has access again (reactivated by {$by->name}). It keeps its earlier password.");

        return self::SUCCESS;
    }
}
