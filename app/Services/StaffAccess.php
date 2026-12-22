<?php

namespace App\Services;

use App\Models\StaffAccessChange;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Deactivate = remove access, keep the account and its history. A deactivated
 * account cannot sign in or act; its records, names and links stay as they
 * are. Each change is logged in staff_access_changes, which is never edited.
 */
class StaffAccess
{
    /**
     * Deactivates the accounts, all or none. Their sessions end and their
     * remember-me cookies stop working. An account already deactivated is
     * left as it is.
     *
     * @param  iterable<User>  $users
     * @return list<string> e-mails deactivated now
     */
    public function deactivate(iterable $users, User $by, string $reason): array
    {
        $reason = $this->check($by, $reason);
        $users = collect($users);
        if ($users->contains(fn (User $u) => $u->is($by))) {
            throw ValidationException::withMessages(['email' => "{$by->email} cannot deactivate itself. Nothing was changed."]);
        }

        return DB::transaction(function () use ($users, $by, $reason) {
            $done = [];
            foreach ($users as $user) {
                if (! $user->isActive()) {
                    continue;
                }
                $user->forceFill(['deactivated_at' => now(), 'remember_token' => Str::random(60)])->save();
                DB::table('sessions')->where('user_id', $user->id)->delete();
                $this->log($user, StaffAccessChange::DEACTIVATED, $reason, $by);
                $done[] = $user->email;
            }

            return $done;
        });
    }

    /** Gives a deactivated account its access back. */
    public function reactivate(User $user, User $by, string $reason): void
    {
        $reason = $this->check($by, $reason);
        if ($user->isActive()) {
            throw ValidationException::withMessages(['email' => "{$user->email} is active. Nothing was changed."]);
        }

        DB::transaction(function () use ($user, $by, $reason) {
            $user->forceFill(['deactivated_at' => null])->save();
            $this->log($user, StaffAccessChange::REACTIVATED, $reason, $by);
        });
    }

    private function check(User $by, string $reason): string
    {
        if (! $by->hasRole('admin')) {
            throw new AuthorizationException('Only an active admin account can change staff access.');
        }
        if (! $by->hasPersonalName()) {
            throw ValidationException::withMessages(['by' => "The change is logged under the account name, and \"{$by->name}\" does not identify a person. Nothing was changed."]);
        }
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'Say why (up to 500 characters). Nothing was changed.']);
        }

        return $reason;
    }

    private function log(User $user, string $action, string $reason, User $by): void
    {
        StaffAccessChange::create([
            'user_id' => $user->id,
            'user_email' => $user->email,
            'user_name' => $user->name,
            'action' => $action,
            'reason' => $reason,
            'done_by' => $by->id,
            'done_by_name' => $by->name,
        ]);
    }
}
