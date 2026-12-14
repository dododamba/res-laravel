<?php

namespace App\Policies;

use App\Models\Taxe;
use App\Models\User;
use App\Policies\Concerns\ChecksRoleSlugs;

/**
 * SEC-003 — Catalogue fiscal : lecture et écriture réservées aux administrateurs
 * (ROLE_ADMIN, ROLE_SUPER_ADMIN). Aucun rôle fiscal dédié n'existe dans le code
 * (RoleAndPermissionSeeder, AgentAccountService) : restriction la plus sûre appliquée.
 */
class TaxePolicy
{
    use ChecksRoleSlugs;

    public function viewAny(User $user): bool
    {
        return self::isAdministrator($user);
    }

    public function view(User $user, ?Taxe $taxe = null): bool
    {
        return self::isAdministrator($user);
    }

    public function create(User $user): bool
    {
        return self::isAdministrator($user);
    }

    public function update(User $user, ?Taxe $taxe = null): bool
    {
        return self::isAdministrator($user);
    }

    public function delete(User $user, ?Taxe $taxe = null): bool
    {
        return self::isAdministrator($user);
    }
}
