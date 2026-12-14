<?php

namespace App\Services\Census;

use Illuminate\Validation\ValidationException;

/**
 * [BE-001 / DEC-019] Résultat de la normalisation d'une fiche terrain (ménage, habitat, opérateur)
 * par RecordCompletenessService.
 *
 * - attributes    : colonnes de la table (snake_case) prêtes pour fill()/forceFill(). Un champ absent
 *                   vaut NULL (jamais une valeur inventée). Contient toujours `est_incomplet` et
 *                   `champs_manquants` (liste, ou NULL si la fiche est complète).
 * - members       : ménage seulement — membres normalisés (colonnes de membres_menage, `id` compris),
 *                   chef inclus ; vide pour habitat/opérateur.
 * - priorites     : ménage seulement — ids de besoins prioritaires vérifiés.
 * - missingFields : champs attendus mais absents (fiche acceptée « incomplète », contrat §3.6 règle 1).
 * - errors        : données invalides {champ: [messages]} (fiche à refuser : 422 ou `rejected`/`validation`,
 *                   contrat §3.6 règle 2). Si non vide, ne rien enregistrer.
 */
final class NormalizedRecord
{
    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<int, array<string, mixed>>  $members
     * @param  array<int, string>  $priorites
     * @param  array<int, string>  $missingFields
     * @param  array<string, array<int, string>>  $errors
     */
    public function __construct(
        public readonly array $attributes,
        public readonly array $members = [],
        public readonly array $priorites = [],
        public readonly array $missingFields = [],
        public readonly array $errors = [],
    ) {}

    public function isValid(): bool
    {
        return $this->errors === [];
    }

    public function isIncomplete(): bool
    {
        return $this->missingFields !== [];
    }

    /** Lève une ValidationException (→ 422 validation_failed sur l'API) si la fiche est invalide. */
    public function throwIfInvalid(): self
    {
        if (! $this->isValid()) {
            throw ValidationException::withMessages($this->errors);
        }

        return $this;
    }
}
