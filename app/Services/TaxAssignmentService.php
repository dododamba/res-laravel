<?php

namespace App\Services;

use App\Enums\TaxeStatut;
use App\Models\Operateur;
use App\Models\Taxe;
use App\Models\TaxeOperateur;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TaxAssignmentService
{
    public function __construct(
        protected TaxCalculationService $calculationService
    ) {}

    /**
     * Détermine et affecte automatiquement les taxes applicables à un opérateur économique.
     */
    public function autoAssignTaxesForOperateur(Operateur $operateur, ?int $anneeFiscale = null): array
    {
        // BE-019 / DEC-032 : année fiscale = année civile en cours par défaut (plus de 2026 en dur).
        $anneeFiscale ??= self::currentFiscalYear();

        $activeTaxes = Taxe::actif()->orderBy('ordre')->get();
        $assigned = [];

        DB::transaction(function () use ($activeTaxes, $operateur, $anneeFiscale, &$assigned) {
            foreach ($activeTaxes as $taxe) {
                if ($this->isTaxApplicableToOperateur($taxe, $operateur)) {
                    $taxeOp = $this->assignTaxToOperateur($operateur, $taxe, $anneeFiscale);
                    // BE-037 / DEC-051 b : créance supprimée pour l'exercice → ni recréée, ni renvoyée.
                    if ($taxeOp !== null) {
                        $assigned[] = $taxeOp;
                    }
                }
            }
        });

        return $assigned;
    }

    /** DEC-032 : exercice fiscal = année civile de la date du jour (fuseau de l'application). */
    public static function currentFiscalYear(): int
    {
        return (int) now()->year;
    }

    /**
     * Vérifie si une taxe s'applique à un opérateur selon ses critères (activité, catégorie, taille, effectif, quartier).
     */
    public function isTaxApplicableToOperateur(Taxe $taxe, Operateur $operateur): bool
    {
        // 1. Les taxes de base (Patente Commerciale & Salubrité) s'appliquent à tous les opérateurs
        if (in_array($taxe->code, ['PAT-COMM', 'TAX-SALU'])) {
            return true;
        }

        // 2. Licence de débit de boissons
        if ($taxe->code === 'LIC-BOIS') {
            $catNom = Str::lower($operateur->categorie?->nom ?? '');
            $opNom = Str::lower($operateur->nom_commercial ?? '');

            return Str::contains($catNom, ['boisson', 'bar', 'maquis', 'restaurant', 'nuit', 'hôtellerie']) ||
                   Str::contains($opNom, ['bar', 'maquis', 'lounge', 'resto', 'cave', 'pub', 'club']);
        }

        // 3. Occupation du domaine public
        if ($taxe->code === 'ODP-TERR') {
            $catNom = Str::lower($operateur->categorie?->nom ?? '');

            return Str::contains($catNom, ['marché', 'kiosque', 'terrasse', 'vendeur', 'restauration', 'artisanat']);
        }

        // 4. Publicités & Enseignes
        if ($taxe->code === 'PUB-ENSI') {
            // S'applique aux entreprises moyennes et grandes ou secteurs commerciaux avec enseigne
            return in_array($operateur->taille?->value ?? '', ['petite', 'moyenne', 'grande']) || $operateur->effectif_total >= 5;
        }

        // 5. Droits de place & Stationnement
        if ($taxe->code === 'TAX-STAT') {
            $catNom = Str::lower($operateur->categorie?->nom ?? '');

            return Str::contains($catNom, ['transport', 'logistique', 'garage', 'parking', 'marché']);
        }

        // 6. Règle générique via le champ JSON regles_affectation si présent
        if (! empty($taxe->regles_affectation)) {
            $rules = $taxe->regles_affectation;
            if (isset($rules['categories']) && is_array($rules['categories'])) {
                if (in_array($operateur->categorie_id, $rules['categories'])) {
                    return true;
                }
            }
            if (isset($rules['quartiers']) && is_array($rules['quartiers'])) {
                if (in_array($operateur->quartier_id, $rules['quartiers'])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Crée ou met à jour l'affectation d'une taxe à un opérateur.
     *
     * BE-037 / DEC-051 b : la recherche inclut les créances supprimées logiquement. Une créance supprimée
     * pour (opérateur, taxe, exercice) n'est ni recréée ni restaurée : la méthode renvoie alors null
     * (l'index unique DB-023 interdirait de toute façon une seconde ligne). Création concurrente refusée
     * par ce même index → la créance créée par l'autre traitement est renvoyée (jamais d'erreur SQL).
     */
    public function assignTaxToOperateur(Operateur $operateur, Taxe $taxe, ?int $anneeFiscale = null): ?TaxeOperateur
    {
        $anneeFiscale ??= self::currentFiscalYear();

        $existing = $this->findAssessment($operateur, $taxe, $anneeFiscale);

        if ($existing?->trashed()) {
            return null;
        }

        if ($existing) {
            // Si la taxe est déjà soldée, on ne réinitialise pas le montant dû.
            // BE-019 : la créance d'un exercice passé garde le montant fixé à l'époque (plus de
            // recalcul rétroactif au tarif ou à l'effectif d'aujourd'hui) ; seul son solde/statut est mis à jour.
            if (! $existing->est_solde) {
                if ((int) $existing->annee_fiscale >= self::currentFiscalYear()) {
                    $existing->montant_attendu = $this->calculationService->calculateAmountForOperateur($taxe, $operateur);
                }
                $this->calculationService->updateTaxeOperateurStatus($existing);
            }

            return $existing;
        }

        $created = $this->createAssessmentIfAbsent($operateur, $taxe, $anneeFiscale);
        if ($created) {
            return $created;
        }

        // Créée entre-temps par un autre traitement : on la renvoie telle quelle (sauf si supprimée).
        $concurrent = $this->findAssessment($operateur, $taxe, $anneeFiscale);

        return $concurrent && ! $concurrent->trashed() ? $concurrent : null;
    }

    /** Créance (opérateur, taxe, exercice), supprimées logiquement comprises (clé de l'index unique DB-023). */
    public function findAssessment(Operateur $operateur, Taxe $taxe, int $anneeFiscale): ?TaxeOperateur
    {
        return TaxeOperateur::withTrashed()
            ->where('operateur_id', $operateur->id)
            ->where('taxe_id', $taxe->id)
            ->where('annee_fiscale', $anneeFiscale)
            ->first();
    }

    /**
     * BE-037 : crée la créance, ou renvoie null si l'index unique DB-023 la refuse (ligne créée entre-temps
     * par un traitement concurrent, ou ligne supprimée logiquement). L'insertion est faite dans un point de
     * sauvegarde (transaction imbriquée) : l'échec n'annule pas la transaction de l'appelant.
     */
    public function createAssessmentIfAbsent(Operateur $operateur, Taxe $taxe, int $anneeFiscale): ?TaxeOperateur
    {
        try {
            return DB::transaction(fn () => $this->createAssessment($operateur, $taxe, $anneeFiscale));
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    /**
     * Crée une créance (TaxeOperateur) pour l'exercice donné, au tarif et selon les règles de calcul
     * actuelles (montant, date limite). N'effectue AUCUN contrôle d'existence : l'appelant s'en charge
     * (assignTaxToOperateur, AnnualTaxAssessmentService). Lève UniqueConstraintViolationException si la
     * créance existe déjà (index DB-023) : préférer createAssessmentIfAbsent().
     */
    public function createAssessment(Operateur $operateur, Taxe $taxe, int $anneeFiscale): TaxeOperateur
    {
        $montantAttendu = $this->calculationService->calculateAmountForOperateur($taxe, $operateur);
        $dueDate = $this->calculationService->calculateDueDate($taxe, $anneeFiscale);

        $uuid = (string) Str::uuid();
        $taxeOp = TaxeOperateur::create([
            'id' => $uuid,
            'uuid' => $uuid,
            'operateur_id' => $operateur->id,
            'taxe_id' => $taxe->id,
            'annee_fiscale' => $anneeFiscale,
            'montant_attendu' => $montantAttendu,
            'montant_paye' => 0,
            'reste_a_payer' => $montantAttendu,
            'date_limite' => $dueDate,
            'statut' => TaxeStatut::A_PAYER,
        ]);

        return $this->calculationService->updateTaxeOperateurStatus($taxeOp);
    }
}
