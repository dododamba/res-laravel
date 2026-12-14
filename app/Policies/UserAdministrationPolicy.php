<?php

namespace App\Policies;

use App\Models\Parameters\Fonction;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Policies\Concerns\ChecksRoleSlugs;
use Illuminate\Auth\Access\Response;

/**
 * SEC-011 — Garde hiérarchique de l'administration des comptes (API admin/*).
 *
 * Règles (un super-administrateur passe toujours) :
 *  1. Seul un super-admin crée, modifie (profil, mot de passe, statut, rôles), archive un super-admin
 *     ou modifie ses permissions.
 *  2. Seul un super-admin attribue le rôle ROLE_SUPER_ADMIN (directement ou via la fonction
 *     d'agent SUPER_ADMIN, cf. AgentAccountService::resolveRoleSlug).
 *  3. Un administrateur ne modifie ni ses propres rôles ni ses propres permissions.
 *  4. Un administrateur n'accorde pas une permission qu'il ne détient pas lui-même.
 *
 * Abilities enregistrées dans bootstrap/app.php (préfixe `admin.`).
 */
class UserAdministrationPolicy
{
    use ChecksRoleSlugs;

    /** Modifier / archiver un compte existant. */
    public function manageUser(User $actor, User $target): Response
    {
        if (self::isSuperAdmin($target) && ! self::isSuperAdmin($actor)) {
            return Response::deny('Seul un super-administrateur peut modifier un compte super-administrateur.');
        }

        return Response::allow();
    }

    /** Attribuer un ensemble de rôles (création ou modification). */
    public function assignRoles(User $actor, array $roleIds, ?User $target = null): Response
    {
        if (self::isSuperAdmin($actor)) {
            return Response::allow();
        }

        $grantsSuperAdmin = Role::query()->whereIn('id', $roleIds)->where('slug', 'ROLE_SUPER_ADMIN')->exists();
        if ($grantsSuperAdmin) {
            return Response::deny('Seul un super-administrateur peut attribuer le rôle super-administrateur.');
        }

        if ($target && $target->is($actor)) {
            $current = $actor->roles()->pluck('roles.id')->map(fn ($id) => (string) $id)->sort()->values()->all();
            $wanted = collect($roleIds)->map(fn ($id) => (string) $id)->unique()->sort()->values()->all();
            if ($current !== $wanted) {
                return Response::deny('Vous ne pouvez pas modifier vos propres rôles.');
            }
        }

        return Response::allow();
    }

    /** Modifier les surcharges de permissions d'un compte. */
    public function managePermissions(User $actor, User $target, array $overrides = []): Response
    {
        if (self::isSuperAdmin($actor)) {
            return Response::allow();
        }

        if (self::isSuperAdmin($target)) {
            return Response::deny('Seul un super-administrateur peut modifier les permissions d\'un super-administrateur.');
        }

        if ($target->is($actor)) {
            return Response::deny('Vous ne pouvez pas modifier vos propres permissions.');
        }

        $granted = collect($overrides)->filter(fn ($status) => $status === 'grant')->keys()
            ->map(fn ($id) => (string) $id);
        if ($granted->isNotEmpty()) {
            $held = self::heldPermissionIds($actor);
            $missing = $granted->reject(fn ($id) => $held->contains($id));
            if ($missing->isNotEmpty()) {
                return Response::deny('Vous ne pouvez pas accorder une permission que vous ne détenez pas.');
            }
        }

        return Response::allow();
    }

    /** Créer / modifier un agent avec une fonction donnée (la fonction détermine le rôle du compte). */
    public function assignFonction(User $actor, ?string $fonctionId): Response
    {
        if (self::isSuperAdmin($actor) || ! $fonctionId) {
            return Response::allow();
        }

        $code = strtoupper((string) Fonction::query()->whereKey($fonctionId)->value('code'));
        if ($code === 'SUPER_ADMIN') {
            return Response::deny('Seul un super-administrateur peut créer un agent de fonction super-administrateur.');
        }

        return Response::allow();
    }

    /** Permissions effectives de l'acteur : rôles + surcharges accordées − surcharges retirées. */
    private static function heldPermissionIds(User $actor)
    {
        $fromRoles = Permission::query()
            ->whereHas('roles', fn ($q) => $q->whereIn('roles.id', $actor->roles()->pluck('roles.id')))
            ->pluck('permissions.id');

        $overrides = $actor->permissions()->get();
        $grantedDirect = $overrides->filter(fn ($p) => (bool) $p->pivot->is_granted)->pluck('id');
        $revoked = $overrides->reject(fn ($p) => (bool) $p->pivot->is_granted)->pluck('id')
            ->map(fn ($id) => (string) $id);

        return $fromRoles->merge($grantedDirect)->map(fn ($id) => (string) $id)->unique()
            ->reject(fn ($id) => $revoked->contains($id))->values();
    }
}
