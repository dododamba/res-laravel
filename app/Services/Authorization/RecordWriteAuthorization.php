<?php

namespace App\Services\Authorization;

use App\Models\Operateur;
use App\Models\Parameters\Carre;
use App\Models\Parameters\Quartier;
use App\Models\User;
use App\Services\AgentScopeService;
use Illuminate\Database\Eloquent\Model;

/**
 * Brique d'autorisation d'écriture terrain (SEC-004, SEC-005) — a03.
 *
 * Point d'entrée unique pour décider si un utilisateur peut écrire une fiche terrain (ménage,
 * habitat, opérateur) ou encaisser pour un opérateur. Ne lève rien : renvoie une WriteDecision
 * que l'appelant traduit (résultat de fiche /sync, 403/422/409, erreur de lot).
 *
 * Règles (DEC-041, BE-015/DEC-033, DEC-013) :
 *  1. Rôle : administrateur (ROLE_ADMIN, ROLE_SUPER_ADMIN, slug exact) ou ROLE_ENQUETEUR → peut
 *     écrire. Rôle en lecture seule identifié (ROLE_CHEF_CARRE, ROLE_DELEGUE, décrits « lecture
 *     seule » par RoleAndPermissionSeeder) sans rôle d'écriture → `forbidden_role`. Autres rôles
 *     ou aucun rôle → comportement actuel conservé (autorisé, sous réserve du périmètre) en
 *     attendant DEC-013.
 *  2. Fiche terrain : quartier obligatoire (`location_required`) et existant ; carré FACULTATIF
 *     (FORM-001 / DEC-081, révise DEC-041) mais, s'il est renseigné, existant (`unknown_location`) et
 *     appartenant au quartier (`carre_not_in_quartier`). S'applique aussi aux administrateurs (règle de
 *     donnée, pas de périmètre). Carré exigé (`location_required`) de l'agent affecté à des carrés précis
 *     de ce quartier : sans lui, sa zone n'est pas vérifiable.
 *  3. Périmètre (non-administrateurs) = affectations actives (statut, dates) :
 *     - affectation AU CARRÉ (carre_id renseigné) → ce carré seulement ;
 *     - affectation AU QUARTIER (carre_id vide) → tous les carrés du quartier.
 *     Granularité la plus sûre en attendant DEC-033 (BE-015) ; ne retire rien à une affectation
 *     au quartier. Hors périmètre → `out_of_scope`.
 *  4. Fiche existante (même uuid) : située hors périmètre → `existing_out_of_scope` ; enquêteur
 *     différent de l'appelant → `owned_by_other_agent`. Les administrateurs ne sont pas concernés.
 */
class RecordWriteAuthorization
{
    public const WRITER_ROLES = ['ROLE_ENQUETEUR'];

    public const READ_ONLY_ROLES = ['ROLE_CHEF_CARRE', 'ROLE_DELEGUE'];

    /** @var array<string, array{quartiers: array<int,string>, carres: array<int,string>}> */
    private array $scopeCache = [];

    /** @var array<string, array<int,string>> */
    private array $roleCache = [];

    public function __construct(private readonly AgentScopeService $scope) {}

    /**
     * Contrôle complet d'écriture d'une fiche terrain.
     *
     * @param  Model|null  $existing  fiche déjà présente avec le même uuid, chargée SANS scope global
     *                                (voir findExisting()) ; null pour une création.
     */
    public function canWriteRecord(?User $user, mixed $quartierId, mixed $carreId, ?Model $existing = null): WriteDecision
    {
        if (! $user) {
            return WriteDecision::deny(WriteDecision::UNAUTHENTICATED, 'Authentification requise.');
        }

        $isAdmin = $this->scope->isAdmin($user);

        if (! $isAdmin && $this->hasOnlyReadOnlyRoles($user)) {
            return WriteDecision::deny(
                WriteDecision::FORBIDDEN_ROLE,
                "Votre rôle ne permet pas d'enregistrer ou de modifier des fiches terrain."
            );
        }

        $location = $this->validateLocation($quartierId, $carreId);
        if ($location instanceof WriteDecision) {
            return $location;
        }

        if ($isAdmin) {
            return WriteDecision::allow();
        }

        if (! $this->inScope($user, (string) $quartierId, (string) $carreId)) {
            if (($carreId === null || $carreId === '') && $this->hasCarreAssignmentIn($user, (string) $quartierId)) {
                return WriteDecision::deny(
                    WriteDecision::LOCATION_REQUIRED,
                    'Votre affectation est limitée à certains carrés de ce quartier : indiquez le carré.',
                    ['carre_id' => ['Le carré est obligatoire pour votre affectation.']]
                );
            }

            return WriteDecision::deny(
                WriteDecision::OUT_OF_SCOPE,
                "Ce quartier ou ce carré n'est pas dans votre zone d'affectation."
            );
        }

        if ($existing) {
            return $this->checkExisting($user, $existing);
        }

        return WriteDecision::allow();
    }

    /**
     * Variante pour un push /sync : retrouve la fiche existante (sans scope global, archivées
     * comprises) puis applique canWriteRecord().
     *
     * @param  class-string<Model>  $modelClass  Recensement, Maison ou Operateur
     */
    public function canWriteSyncRecord(?User $user, string $modelClass, mixed $uuid, mixed $quartierId, mixed $carreId): WriteDecision
    {
        return $this->canWriteRecord($user, $quartierId, $carreId, $this->findExisting($modelClass, $uuid));
    }

    /**
     * Fiche existante pour un uuid, en ignorant UserRecordFilterScope et SoftDeletes : une fiche
     * hors périmètre ou archivée doit être vue pour ne pas être écrasée.
     *
     * @param  class-string<Model>  $modelClass
     */
    public function findExisting(string $modelClass, mixed $uuid): ?Model
    {
        if ($uuid === null || $uuid === '') {
            return null;
        }

        return $modelClass::query()->withoutGlobalScopes()->whereKey($uuid)->first();
    }

    /**
     * Encaissement (SEC-005) : l'opérateur doit être dans le périmètre de l'appelant. Pas de contrôle
     * de rôle ici (SEC-022 / DEC-013 en attente) ; l'opérateur n'a pas besoin d'un carré si
     * l'appelant est affecté au quartier entier.
     */
    public function canCollectFor(?User $user, ?Operateur $operateur): WriteDecision
    {
        if (! $user) {
            return WriteDecision::deny(WriteDecision::UNAUTHENTICATED, 'Authentification requise.');
        }

        if ($this->scope->isAdmin($user)) {
            return WriteDecision::allow();
        }

        $quartierId = $operateur?->quartier_id;
        $carreId = $operateur?->carre_id;

        if ($operateur && $this->inScope($user, $quartierId === null ? null : (string) $quartierId, $carreId === null ? null : (string) $carreId)) {
            return WriteDecision::allow();
        }

        return WriteDecision::deny(
            WriteDecision::OUT_OF_SCOPE,
            "Vous n'êtes pas affecté dans la zone de cet opérateur."
        );
    }

    /**
     * Le couple (quartier, carré) est-il dans le périmètre d'écriture de l'utilisateur ?
     * Carré null : seule une affectation au quartier entier convient.
     */
    public function inScope(User $user, ?string $quartierId, ?string $carreId): bool
    {
        if ($this->scope->isAdmin($user)) {
            return true;
        }

        $scope = $this->writeScope($user);

        if ($carreId !== null && $carreId !== '') {
            if (in_array($carreId, $scope['carres'], true)) {
                return true;
            }

            $carreQuartier = Carre::query()->whereKey($carreId)->value('quartier_id');

            return $carreQuartier !== null && in_array((string) $carreQuartier, $scope['quartiers'], true);
        }

        return $quartierId !== null && $quartierId !== '' && in_array($quartierId, $scope['quartiers'], true);
    }

    /**
     * Périmètre d'écriture : quartiers affectés en entier, et carrés affectés individuellement.
     *
     * @return array{quartiers: array<int,string>, carres: array<int,string>}
     */
    public function writeScope(User $user): array
    {
        return $this->scopeCache[(string) $user->getKey()] ??= (function () use ($user) {
            $quartiers = [];
            $carres = [];
            foreach ($this->scope->getActiveAssignments($user) as $aff) {
                if (! empty($aff->carre_id)) {
                    $carres[] = (string) $aff->carre_id;
                } elseif (! empty($aff->quartier_id)) {
                    $quartiers[] = (string) $aff->quartier_id;
                }
            }

            return ['quartiers' => array_values(array_unique($quartiers)), 'carres' => array_values(array_unique($carres))];
        })();
    }

    /** L'agent est-il affecté à un ou plusieurs carrés précis de ce quartier ? */
    private function hasCarreAssignmentIn(User $user, string $quartierId): bool
    {
        $carres = $this->writeScope($user)['carres'];

        return $carres !== [] && Carre::query()->whereKey($carres)->where('quartier_id', $quartierId)->exists();
    }

    /** Règles de donnée sur la localisation (sans périmètre) ; null si elle est valide. */
    public function validateLocation(mixed $quartierId, mixed $carreId): ?WriteDecision
    {
        if ($quartierId === null || $quartierId === '') {
            return WriteDecision::deny(
                WriteDecision::LOCATION_REQUIRED,
                'Le quartier est obligatoire pour une fiche terrain.',
                ['quartier_id' => ['Le quartier est obligatoire.']]
            );
        }

        if (! is_scalar($quartierId) || ($carreId !== null && ! is_scalar($carreId))) {
            return WriteDecision::deny(WriteDecision::UNKNOWN_LOCATION, 'Quartier ou carré invalide.', [
                is_scalar($quartierId) ? 'carre_id' : 'quartier_id' => ['Identifiant invalide.'],
            ]);
        }

        if ($carreId === null || $carreId === '') {
            return Quartier::query()->whereKey((string) $quartierId)->exists() ? null
                : WriteDecision::deny(WriteDecision::UNKNOWN_LOCATION, 'Le quartier indiqué est inconnu.', [
                    'quartier_id' => ['Quartier inconnu.'],
                ]);
        }

        $carreQuartier = Carre::query()->whereKey((string) $carreId)->value('quartier_id');
        if ($carreQuartier === null) {
            return WriteDecision::deny(WriteDecision::UNKNOWN_LOCATION, 'Le carré indiqué est inconnu.', [
                'carre_id' => ['Carré inconnu.'],
            ]);
        }

        if ((string) $carreQuartier !== (string) $quartierId) {
            return WriteDecision::deny(
                WriteDecision::CARRE_NOT_IN_QUARTIER,
                "Le carré indiqué n'appartient pas au quartier indiqué.",
                ['carre_id' => ["Ce carré n'appartient pas au quartier sélectionné."]]
            );
        }

        return null;
    }

    private function checkExisting(User $user, Model $existing): WriteDecision
    {
        $carreId = $existing->getAttribute('carre_id');
        $quartierId = $existing->getAttribute('quartier_id');
        if (($quartierId === null || $quartierId === '') && $carreId) {
            $quartierId = Carre::query()->withTrashed()->whereKey($carreId)->value('quartier_id');
        }

        $agentId = $user->agent?->id;
        $ownerId = $existing->getAttribute('enqueteur_id');
        $isOwner = $ownerId !== null && $agentId !== null && (string) $ownerId === (string) $agentId;

        $hasLocation = ($quartierId !== null && $quartierId !== '') || ($carreId !== null && $carreId !== '');
        $existingInScope = $hasLocation
            ? $this->inScope($user, $quartierId === null ? null : (string) $quartierId, $carreId === null ? null : (string) $carreId)
            : $isOwner;

        // FORM-001 : fiche saisie sans carré par cet agent, ensuite limité à des carrés de ce quartier. Il peut la
        // compléter ; la nouvelle localisation, elle, reste contrôlée (un de ses carrés est exigé).
        if (! $existingInScope && $isOwner && ! $carreId && $quartierId) {
            $existingInScope = $this->hasCarreAssignmentIn($user, (string) $quartierId);
        }

        if (! $existingInScope) {
            return WriteDecision::deny(
                WriteDecision::EXISTING_OUT_OF_SCOPE,
                "Cette fiche existe déjà hors de votre zone d'affectation : elle ne peut pas être modifiée."
            );
        }

        if ($ownerId !== null && ! $isOwner) {
            return WriteDecision::deny(
                WriteDecision::OWNED_BY_OTHER_AGENT,
                'Cette fiche a été enregistrée par un autre enquêteur : elle ne peut pas être modifiée.'
            );
        }

        return WriteDecision::allow();
    }

    private function hasOnlyReadOnlyRoles(User $user): bool
    {
        $slugs = $this->roleCache[(string) $user->getKey()] ??= $user->roles()->pluck('slug')->map(fn ($s) => (string) $s)->all();

        if (array_intersect($slugs, self::WRITER_ROLES)) {
            return false;
        }

        return (bool) array_intersect($slugs, self::READ_ONLY_ROLES);
    }
}
