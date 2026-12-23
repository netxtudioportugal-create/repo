<?php

namespace App\Enums;

enum StaffRole: string
{
    case Admin = 'admin';
    case BcbaReviewer = 'bcba_reviewer';

    /**
     * One person's individual account holding two permissions: BCBA content
     * review and IP clearance (record, void and note IP entries). Nothing
     * else: no fairness or language review, export, release or retire.
     */
    case BcbaIpReviewer = 'bcba_ip_reviewer';

    /**
     * IP clearance only: record, void and note IP entries, under the same
     * checks as admin (signed IP Clearance Authorization, a person's name on
     * the account). No review step, export, release or retire.
     */
    case IpClearance = 'ip_clearance';
    case FairnessReviewer = 'fairness_reviewer';
    case LanguageReviewer = 'language_reviewer';
    case Tester = 'tester';

    /** Read-only: sees items, statuses, versions and screens. Changes nothing. */
    case Viewer = 'viewer';

    /** Permission to record, void and note IP clearance entries. */
    public const IP_CLEARANCE = 'ip_clearance';

    /**
     * Does this role carry the permission $permission (a role value, or
     * ip_clearance)? Admin carries all of them; Viewer is handled by the caller.
     */
    public function covers(string $permission): bool
    {
        return match ($this) {
            self::Admin => true,
            self::IpClearance => $permission === self::IP_CLEARANCE,
            self::BcbaIpReviewer => in_array($permission, [self::BcbaIpReviewer->value, self::BcbaReviewer->value, self::IP_CLEARANCE], true),
            default => $this->value === $permission,
        };
    }
}
