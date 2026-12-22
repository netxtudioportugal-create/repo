<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class ListStaffUsers extends Command
{
    protected $signature = 'staff:list';

    protected $description = 'List the staff accounts: e-mail, display name, role, and whether the name identifies a person. Read only.';

    public function handle(): int
    {
        $this->table(['E-mail', 'Display name', 'Role', 'Name identifies a person', 'Created (UTC)'], User::orderBy('id')->get()->map(fn (User $u) => [
            $u->email, $u->name, $u->role->value.($u->isReadOnly() ? ' (read-only)' : '').($u->role === \App\Enums\StaffRole::LanguageReviewer ? ' ('.implode(', ', $u->reviewLocales() ?? ['every language']).')' : ''),
            $u->hasPersonalName() ? 'yes' : 'no: decisions and entries are refused',
            $u->created_at?->utc()->format('Y-m-d H:i'),
        ])->all());
        $this->line('Read only: nothing was changed.');

        return self::SUCCESS;
    }
}
