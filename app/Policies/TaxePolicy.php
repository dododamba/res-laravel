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

    /**
     * [BE-019 / DEC-044 / DEC-047] Action de masse « créer les créances de l'exercice » :
     * capacité distincte de `create` (création d'une taxe du catalogue) pour pouvoir faire évoluer
     * l'une sans l'autre (ex. rôle fiscal dédié après DEC-013). Règle actuelle : administrateurs
     * (ROLE_ADMIN, ROLE_SUPER_ADMIN), slug exact (SEC-020).
     */
    public function assessFiscalYear(User $user): bool
    {
        return self::isAdministrator($user);
    }
}
