<?php

namespace App\Services\Authorization;

/**
 * Résultat d'un contrôle d'écriture (SEC-004 / SEC-005) rendu par RecordWriteAuthorization.
 *
 * `code` est le motif fin (stable, machine) ; reason(), syncStatus(), httpStatus() et apiCode()
 * le traduisent dans les termes du contrat gelé (ref/API_CONTRACT.md §1.2, §3.6, §3.10).
 */
final class WriteDecision
{
    /** Quartier ou carré absent (DEC-041). */
    public const LOCATION_REQUIRED = 'location_required';

    /** Carré inconnu (ou archivé). */
    public const UNKNOWN_LOCATION = 'unknown_location';

    /** Le carré transmis n'appartient pas au quartier transmis. */
    public const CARRE_NOT_IN_QUARTIER = 'carre_not_in_quartier';

    /** Quartier/carré hors des affectations actives de l'appelant. */
    public const OUT_OF_SCOPE = 'out_of_scope';

    /** La fiche existante (même uuid) est située hors du périmètre de l'appelant. */
    public const EXISTING_OUT_OF_SCOPE = 'existing_out_of_scope';

    /** Rôle en lecture seule (DEC-013 en attente pour la liste définitive). */
    public const FORBIDDEN_ROLE = 'forbidden_role';

    /** La fiche existante (même uuid) appartient à un autre enquêteur. */
    public const OWNED_BY_OTHER_AGENT = 'owned_by_other_agent';

    /** Aucun utilisateur authentifié. */
    public const UNAUTHENTICATED = 'unauthenticated';

    private function __construct(
        public readonly bool $allowed,
        public readonly ?string $code,
        public readonly string $message,
        /** @var array<string, array<int, string>> */
        public readonly array $errors = [],
    ) {}

    public static function allow(): self
    {
        return new self(true, null, '');
    }

    public static function deny(string $code, string $message, array $errors = []): self
    {
        return new self(false, $code, $message, $errors);
    }

    public function denied(): bool
    {
        return ! $this->allowed;
    }

    /**
     * Motif du contrat /sync §3.6 : validation | out_of_scope | forbidden_role | owned_by_other_agent.
     */
    public function reason(): ?string
    {
        return match ($this->code) {
            null => null,
            self::LOCATION_REQUIRED, self::UNKNOWN_LOCATION, self::CARRE_NOT_IN_QUARTIER => 'validation',
            self::OUT_OF_SCOPE, self::EXISTING_OUT_OF_SCOPE => 'out_of_scope',
            self::FORBIDDEN_ROLE, self::UNAUTHENTICATED => 'forbidden_role',
            self::OWNED_BY_OTHER_AGENT => 'owned_by_other_agent',
            default => 'validation',
        };
    }

    /**
     * Statut de fiche du contrat /sync §3.6 : `rejected`, ou `conflict` pour une fiche d'un autre enquêteur.
     */
    public function syncStatus(): ?string
    {
        if ($this->allowed) {
            return null;
        }

        return $this->code === self::OWNED_BY_OTHER_AGENT ? 'conflict' : 'rejected';
    }

    /** Statut HTTP pour un endpoint unitaire (422 validation, 403 périmètre/rôle, 409 propriétaire). */
    public function httpStatus(): int
    {
        return match ($this->reason()) {
            null => 200,
            'validation' => 422,
            'owned_by_other_agent' => 409,
            default => $this->code === self::UNAUTHENTICATED ? 401 : 403,
        };
    }

    /** `code` de l'enveloppe d'erreur §1.2 correspondant à httpStatus(). */
    public function apiCode(): ?string
    {
        return match ($this->httpStatus()) {
            200 => null,
            401 => 'unauthenticated',
            409 => 'conflict',
            422 => 'validation_failed',
            default => 'forbidden',
        };
    }

    /**
     * Lève WriteDeniedException (rendue en JSON selon le contrat) si la décision est un refus.
     */
    public function throwIfDenied(): void
    {
        if ($this->denied()) {
            throw new WriteDeniedException($this);
        }
    }

    public function toArray(): array
    {
        return [
            'allowed' => $this->allowed,
            'code' => $this->code,
            'reason' => $this->reason(),
            'status' => $this->syncStatus(),
            'message' => $this->message,
            'errors' => $this->errors,
        ];
    }
}
