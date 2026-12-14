<?php

namespace App\Policies;

use App\Models\Exoneration;
use App\Models\User;
use App\Policies\Concerns\ChecksRoleSlugs;

/**
 * SEC-003 — Exonérations : réservées aux administrateurs (ROLE_ADMIN, ROLE_SUPER_ADMIN).
 * La règle métier fine « qui accorde une exonération, plafond » (DEC-030) est en attente
 * humain : restriction la plus sûre appliquée en attendant.
 */
class ExonerationPolicy
{
    use ChecksRoleSlugs;

    public function viewAny(User $user): bool
    {
        return self::isAdministrator($user);
    }

    public function create(User $user): bool
    {
        return self::isAdministrator($user);
    }
}
