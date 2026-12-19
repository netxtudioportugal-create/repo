<?php

namespace App\Models;

use App\Enums\StaffRole;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/** Staff member (admin, reviewer, tester). Candidates are Learners, not Users. */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    protected $fillable = ['name', 'email', 'password', 'role'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => StaffRole::class,
        ];
    }

    public function isReadOnly(): bool
    {
        return $this->role === StaffRole::Viewer;
    }

    /**
     * May this account take an action that needs $role (null: any acting staff)?
     * A read-only account can never act, whatever the role asked for.
     */
    public function hasRole(?string $role): bool
    {
        if ($this->isReadOnly()) {
            return false;
        }

        if ($role === null) {
            return true;
        }

        return $this->role === StaffRole::Admin || $this->role->value === $role;
    }

    /**
     * True when the account name is a person's full name (at least two words,
     * not an e-mail address, not a role or generic word such as "Admin").
     * Decisions are recorded under this name, so it must identify the person.
     */
    public function hasPersonalName(): bool
    {
        return self::isPersonalName((string) $this->name);
    }

    /** The same check for a name given on its own (for example who decided, or who entered a record). */
    public static function isPersonalName(string $name): bool
    {
        $name = trim($name);
        $generic = ['admin', 'administrator', 'staff', 'user', 'test', 'tester', 'root', 'console', 'system', 'reviewer', 'viewer'];
        foreach (\App\Enums\StaffRole::cases() as $role) {
            $generic[] = str_replace('_', ' ', $role->value);
        }

        return ! str_contains($name, '@')
            && ! in_array(mb_strtolower($name), $generic, true)
            && preg_match_all('/\p{L}{2,}/u', $name) >= 2;
    }
}
