<?php

namespace App\Rules;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** A value saved as who decided, reviewed or signed must name a person, never a role or a generic account. */
class PersonalName implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value !== null && $value !== '' && (! is_string($value) || ! User::isPersonalName($value))) {
            $fail("\"{$value}\" does not identify a person: give the full name (not a role, an account name such as \"Admin\" or an e-mail).");
        }
    }
}
