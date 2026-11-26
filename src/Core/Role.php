<?php
declare(strict_types=1);

namespace Sernuvio\Core;

final class Role
{
    public const ADMIN = 'admin';
    public const CLUSTER_ADMIN = 'cluster_admin';
    public const USER = 'user';

    /** @return list<string> */
    public static function all(): array
    {
        return [self::ADMIN, self::USER, self::CLUSTER_ADMIN];
    }

    public static function isValid(string $role): bool
    {
        return in_array($role, self::all(), true);
    }

    public static function isAdmin(string $role): bool
    {
        return $role === self::ADMIN || $role === self::CLUSTER_ADMIN;
    }
}
