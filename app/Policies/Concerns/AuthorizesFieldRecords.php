<?php

namespace App\Policies\Concerns;

use App\Models\User;
use App\Services\Authorization\RecordWriteAuthorization;
use Illuminate\Database\Eloquent\Model;

/**
 * Règles communes d'écriture des fiches terrain depuis le back-office web (SEC-024) — a03.
 *
 * - Administrateurs (slug exact) : tout, y compris l'archivage.
 * - Création / modification : rôle ROLE_ENQUETEUR (comme MaisonPolicy et RoleAndPermissionSeeder,
 *   seul rôle non administrateur doté de *_CREATE/*_EDIT) ET brique RecordWriteAuthorization
 *   (quartier obligatoire, carré facultatif mais cohérent, périmètre, propriétaire).
 * - Archivage : administrateurs seulement (aucun rôle non administrateur n'a *_DELETE).
 */
trait AuthorizesFieldRecords
{
    use ChecksRoleSlugs;

    public function before(User $user, string $ability): ?bool
    {
        return self::isAdministrator($user) ? true : null;
    }

    /**
     * Sans localisation (affichage du formulaire) : rôle seulement. Avec localisation : contrôle complet.
     */
    public function create(User $user, mixed $quartierId = null, mixed $carreId = null): bool
    {
        if (! self::hasAnyRoleSlug($user, RecordWriteAuthorization::WRITER_ROLES)) {
            return false;
        }

        if (func_num_args() === 1) {
            return true;
        }

        return app(RecordWriteAuthorization::class)->canWriteRecord($user, $quartierId, $carreId)->allowed;
    }

    /**
     * Localisation cible : celle transmise (formulaire), sinon celle de la fiche.
     */
    public function update(User $user, Model $record, mixed $quartierId = null, mixed $carreId = null): bool
    {
        if (! self::hasAnyRoleSlug($user, RecordWriteAuthorization::WRITER_ROLES)) {
            return false;
        }

        // FORM-001 : un carré transmis vide est un carré retiré, pas « celui de la fiche ».
        if (func_num_args() === 2) {
            $quartierId = $record->getAttribute('quartier_id');
            $carreId = $record->getAttribute('carre_id');
        }

        return app(RecordWriteAuthorization::class)->canWriteRecord(
            $user,
            $quartierId,
            $carreId,
            $record
        )->allowed;
    }

    public function delete(User $user, Model $record): bool
    {
        return false;
    }
}
