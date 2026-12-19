<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class SetStaffName extends Command
{
    protected $signature = 'staff:name {email} {name : Full name of the person, e.g. "Americo Silva"}';

    protected $description = 'Set the full name of a staff account. Decisions (IP clearance, voids) are recorded under it.';

    public function handle(): int
    {
        $user = User::where('email', $this->argument('email'))->first();
        if (! $user) {
            $this->error('No staff account with that e-mail.');

            return self::FAILURE;
        }

        $user->name = trim($this->argument('name'));
        if (! $user->hasPersonalName()) {
            $this->error("\"{$user->name}\" does not identify a person: give a full name (at least two words, not a role or an e-mail).");

            return self::FAILURE;
        }
        $user->save();
        $this->info("{$user->email} is now \"{$user->name}\". Entries already recorded keep the name they were recorded under.");

        return self::SUCCESS;
    }
}
