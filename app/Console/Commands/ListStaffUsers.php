<?php

namespace App\Console\Commands;

use App\Enums\StaffRole;
use App\Models\StaffAccessChange;
use App\Models\User;
use Illuminate\Console\Command;

class ListStaffUsers extends Command
{
    protected $signature = 'staff:list';

    protected $description = 'List the staff accounts: e-mail, display name, role, access, and whether the name identifies a person; then every access change. Read only.';

    public function handle(): int
    {
        $this->table(['E-mail', 'Display name', 'Role', 'Access', 'Name identifies a person', 'Created (UTC)'], User::orderBy('id')->get()->map(fn (User $u) => [
            $u->email, $u->name,
            $u->role->value.($u->isReadOnly() ? ' (read-only)' : '').($u->role === StaffRole::LanguageReviewer ? ' ('.implode(', ', $u->reviewLocales() ?? ['every language']).')' : ''),
            $u->isActive() ? 'active' : 'deactivated '.$u->deactivated_at->utc()->format('Y-m-d H:i'),
            $u->hasPersonalName() ? 'yes' : 'no: decisions and entries are refused',
            $u->created_at?->utc()->format('Y-m-d H:i'),
        ])->all());

        $changes = StaffAccessChange::orderBy('id')->get();
        if ($changes->isNotEmpty()) {
            $this->line('Access changes (kept as written):');
            $this->table(['#', 'When (UTC)', 'Account', 'Change', 'By', 'Reason'], $changes->map(fn (StaffAccessChange $c) => [
                $c->id, $c->created_at->utc()->format('Y-m-d H:i'), "{$c->user_email} ({$c->user_name})", $c->action, $c->done_by_name, $c->reason,
            ])->all());
        }
        $this->line('Read only: nothing was changed.');

        return self::SUCCESS;
    }
}
