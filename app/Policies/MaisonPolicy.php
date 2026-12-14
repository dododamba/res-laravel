<?php

namespace App\Policies;

use App\Models\Maison;
use App\Models\User;
use App\Policies\Concerns\ChecksRoleSlugs;

class MaisonPolicy
{
    use ChecksRoleSlugs;

    public function before(User $user, string $ability)
    {
        // SEC-020 : slug exact (plus de LIKE sur le libellé du rôle).
        if (self::isAdministrator($user)) {
            return true;
        }
    }

    public function create(User $user): bool
    {
        return self::hasAnyRoleSlug($user, ['ROLE_ENQUETEUR']);
    }

    public function view(User $user, Maison $maison): bool
    {
        return $user->agent && $maison->enqueteur_id === $user->agent->id;
    }

    public function update(User $user, Maison $maison): bool
    {
        return $user->agent && $maison->enqueteur_id === $user->agent->id;
    }

    public function delete(User $user, Maison $maison): bool
    {
        return $user->agent && $maison->enqueteur_id === $user->agent->id;
    }
}
