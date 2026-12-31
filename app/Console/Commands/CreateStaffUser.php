<?php

namespace App\Console\Commands;

use App\Enums\StaffRole;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class CreateStaffUser extends Command
{
    protected $signature = 'staff:create {email} {--name=} {--role=tester : admin, bcba_reviewer, bcba_ip_reviewer (BCBA review and IP clearance), ip_clearance (IP clearance only), fairness_reviewer, language_reviewer, tester or viewer (read-only)} {--locales= : language_reviewer only: the languages this account reviews, comma-separated (e.g. uk-UA,ru-UA); left out, an existing account keeps its list and a new one reviews every language} {--generate-password : Generate a strong password and print it once, for non-interactive terminals}';

    protected $description = 'Create or update a staff account for the review area';

    public function handle(): int
    {
        $data = [
            'email' => $this->argument('email'),
            'name' => $this->option('name') ?: $this->argument('email'),
            'role' => $this->option('role'),
            'password' => $this->option('generate-password')
                ? ($generated = Str::password(24))
                : $this->secret('Password (12+ characters)'),
        ];

        $v = Validator::make($data, [
            'email' => ['required', 'email'],
            'role' => ['required', Rule::enum(StaffRole::class)],
            'password' => ['required', 'string', 'min:12'],
        ]);

        if ($v->fails()) {
            foreach ($v->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        if (($option = $this->option('locales')) !== null) {
            $locales = array_values(array_unique(array_filter(array_map('trim', explode(',', $option)))));
            $allowed = array_diff(array_keys(config('examprep.locales')), [config('examprep.fallback_locale')]);
            if ($data['role'] !== StaffRole::LanguageReviewer->value) {
                $this->error('--locales is only for a language_reviewer account. Nothing was changed.');

                return self::FAILURE;
            }
            if ($locales === [] || array_diff($locales, $allowed)) {
                $this->error('--locales takes one or more of: '.implode(', ', $allowed).'. Nothing was changed.');

                return self::FAILURE;
            }
            $data['review_locales'] = $locales;
        }

        $user = User::updateOrCreate(['email' => $data['email']], $data);
        $this->info("Staff account ready: {$user->email} ({$user->role->value})");
        if ($user->role === StaffRole::LanguageReviewer) {
            $this->info('Reviews: '.implode(', ', $user->fresh()->reviewLocales() ?? ['every language']).'.');
        }
        if (! $user->fresh()->isActive()) {
            $this->warn("This account is deactivated and still has no access. To give it back: php artisan staff:reactivate {$user->email} --by=... --reason=\"...\"");
        }
        if (! $user->hasPersonalName() && ! $user->isReadOnly()) {
            $this->warn("\"{$user->name}\" does not identify a person: this account cannot decide, review, change a status or export until it has a full name (php artisan staff:name {$user->email} \"First Last\").");
        }

        if (isset($generated)) {
            $this->warn('Password (shown once, store it in a password manager): '.$generated);
        }

        return self::SUCCESS;
    }
}
