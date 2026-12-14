<?php

namespace App\Policies\Concerns;

use App\Models\User;

/**
 * Vérification de rôle par slug EXACT (pas de LIKE sur le libellé, cf. SEC-020).
 * Utilisé par les policies et middlewares d'autorisation de l'API (a03).
 */
trait ChecksRoleSlugs
{
    protected static function hasAnyRoleSlug(?User $user, array $slugs): bool
    {
        if (! $user) {
            return false;
        }

        return $user->roles()->whereIn('slug', $slugs)->exists();
    }

    protected static function isSuperAdmin(?User $user): bool
    {
        return self::hasAnyRoleSlug($user, ['ROLE_SUPER_ADMIN']);
    }

    protected static function isAdministrator(?User $user): bool
    {
        return self::hasAnyRoleSlug($user, ['ROLE_ADMIN', 'ROLE_SUPER_ADMIN']);
    }
}
