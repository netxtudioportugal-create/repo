<?php

namespace App\Models;

use App\Enums\StaffRole;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/** Staff member (admin, reviewer, tester). Candidates are Learners, not Users. */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    protected $fillable = ['name', 'email', 'password', 'role', 'review_locales'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => StaffRole::class,
            'review_locales' => 'array',
            'deactivated_at' => 'datetime',
        ];
    }

    public function isReadOnly(): bool
    {
        return $this->role === StaffRole::Viewer;
    }

    /**
     * Has this account access? A deactivated account keeps its record and
     * history but cannot sign in or act, from the screen or a command.
     * A fresh model without the column set counts as active.
     */
    public function isActive(): bool
    {
        return ($this->getAttributes()['deactivated_at'] ?? null) === null;
    }

    public function accessChanges(): HasMany
    {
        return $this->hasMany(StaffAccessChange::class)->orderBy('id');
    }

    /**
     * May this account take review steps (send to review, send back to draft)?
     * Not read-only accounts, and not ip_clearance accounts, which only record IP.
     */
    public function takesReviewSteps(): bool
    {
        return $this->isActive() && ! $this->isReadOnly() && $this->role !== StaffRole::IpClearance;
    }

    /**
     * The languages this account may review, or null for every language.
     * Read from the stored attributes, so a fresh model without the column set
     * counts as every language.
     *
     * @return list<string>|null
     */
    public function reviewLocales(): ?array
    {
        if (! array_key_exists('review_locales', $this->getAttributes())) {
            return null;
        }

        return $this->review_locales ?: null;
    }

    /** May this account take a language review decision on $locale? */
    public function reviewsLocale(string $locale): bool
    {
        if (! $this->hasRole(StaffRole::LanguageReviewer->value)) {
            return false;
        }
        $locales = $this->reviewLocales();

        return $locales === null || in_array($locale, $locales, true);
    }

    /**
     * May this account take an action that needs $role (null: any acting staff
     * that takes review steps)?
     * A read-only or deactivated account can never act, whatever the role asked for.
     */
    public function hasRole(?string $role): bool
    {
        if ($this->isReadOnly() || ! $this->isActive()) {
            return false;
        }

        if ($role === null) {
            return $this->takesReviewSteps();
        }

        return $this->role->covers($role);
    }

    /**
     * Words that name a role or a generic account, in English and Portuguese:
     * a name holding one ("Admin", "Revisor BCBA", "Revisor de equidade",
     * "Leitor", "Test User") does not identify a person. Credentials after a
     * name ("Americo Silva, MS, BCBA, IBA") are fine.
     */
    public const ROLE_WORDS = [
        'admin', 'administrator', 'administrador', 'administradora', 'staff', 'user', 'usuario', 'usuário', 'utilizador',
        'test', 'teste', 'tester', 'testador', 'root', 'console', 'system', 'sistema', 'account', 'conta',
        'reviewer', 'revisor', 'revisora', 'viewer', 'leitor', 'leitora', 'equidade', 'fairness', 'operator', 'operador',
    ];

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
        if ($name === '' || str_contains($name, '@') || preg_match_all('/\p{L}{2,}/u', $name, $words) < 2) {
            return false;
        }
        foreach ($words[0] as $word) {
            if (in_array(mb_strtolower($word), self::ROLE_WORDS, true)) {
                return false;
            }
        }

        return true;
    }
}
