<?php

namespace App\Services;

use App\Models\Operateur;
use App\Models\Scopes\UserRecordFilterScope;
use App\Models\Taxe;
use App\Models\TaxeOperateur;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * [BE-019 / BE-020 / DEC-032 / DEC-044] Création MANUELLE des créances fiscales d'un exercice.
 *
 * Déclenchée uniquement par un administrateur depuis le back-office (jamais par une tâche planifiée
 * ni par une consultation). Idempotente : ne crée que les créances (opérateur × taxe × exercice)
 * manquantes, selon les règles d'affectation existantes (TaxAssignmentService::isTaxApplicableToOperateur)
 * et de calcul existantes (TaxCalculationService : montant au tarif actuel, date limite selon la
 * périodicité). Ne modifie jamais une créance existante, ni aucune créance d'un autre exercice.
 *
 * Exercices acceptés : l'année civile en cours et la suivante (DEC-032 : exercice = année civile).
 * Un exercice passé est refusé.
 */
class AnnualTaxAssessmentService
{
    public const IGNORE_OPERATEUR_ARCHIVE = 'operateur_archive';

    public const IGNORE_AUCUNE_TAXE_APPLICABLE = 'aucune_taxe_applicable';

    public const IGNORE_CREANCE_SUPPRIMEE = 'creance_supprimee_pour_cet_exercice';

    public function __construct(private readonly TaxAssignmentService $assignment) {}

    /** @return array<int, int> exercices pour lesquels l'action est autorisée */
    public static function allowedFiscalYears(): array
    {
        $current = TaxAssignmentService::currentFiscalYear();

        return [$current, $current + 1];
    }

    /**
     * @return array{
     *     annee_fiscale: int,
     *     taxes_actives: int,
     *     operateurs_examines: int,
     *     creees: int,
     *     deja_presentes: int,
     *     ignorees: array<string, int>
     * }
     *
     * @throws ValidationException exercice non autorisé ou création déjà en cours pour cet exercice
     */
    public function createMissingAssessments(int $anneeFiscale): array
    {
        if (! in_array($anneeFiscale, self::allowedFiscalYears(), true)) {
            throw ValidationException::withMessages([
                'annee_fiscale' => 'Exercice non autorisé : seuls l\'exercice en cours et le suivant ('.implode(', ', self::allowedFiscalYears()).') sont acceptés.',
            ]);
        }

        // Aucun index unique (operateur, taxe, exercice) en base : deux lancements simultanés pourraient
        // créer des doublons. Le verrou sérialise les exécutions pour un même exercice.
        $lock = Cache::lock('fiscal:creances-annuelles:'.$anneeFiscale, 600);

        try {
            return $lock->block(5, fn () => $this->run($anneeFiscale));
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages([
                'annee_fiscale' => 'Une création des créances de cet exercice est déjà en cours. Réessayez dans quelques instants.',
            ]);
        }
    }

    private function run(int $anneeFiscale): array
    {
        return DB::transaction(function () use ($anneeFiscale) {
            $taxes = Taxe::actif()->orderBy('ordre')->get();

            $summary = [
                'annee_fiscale' => $anneeFiscale,
                'taxes_actives' => $taxes->count(),
                'operateurs_examines' => 0,
                'creees' => 0,
                'deja_presentes' => 0,
                'ignorees' => [
                    self::IGNORE_OPERATEUR_ARCHIVE => Operateur::onlyTrashed()
                        ->withoutGlobalScope(UserRecordFilterScope::class)->count(),
                    self::IGNORE_AUCUNE_TAXE_APPLICABLE => 0,
                    self::IGNORE_CREANCE_SUPPRIMEE => 0,
                ],
            ];

            if ($taxes->isEmpty()) {
                return $summary;
            }

            // Créances déjà connues pour cet exercice (y compris supprimées) : clé « operateur|taxe ».
            $existing = TaxeOperateur::withTrashed()
                ->where('annee_fiscale', $anneeFiscale)
                ->get(['operateur_id', 'taxe_id', 'deleted_at'])
                ->mapWithKeys(fn ($t) => [$t->operateur_id.'|'.$t->taxe_id => $t->deleted_at !== null]);

            Operateur::query()
                ->withoutGlobalScope(UserRecordFilterScope::class) // action communale : tout le territoire
                ->with('categorie')
                ->chunkById(200, function ($operateurs) use ($taxes, $anneeFiscale, $existing, &$summary) {
                    foreach ($operateurs as $operateur) {
                        $summary['operateurs_examines']++;
                        $applicable = 0;

                        foreach ($taxes as $taxe) {
                            if (! $this->assignment->isTaxApplicableToOperateur($taxe, $operateur)) {
                                continue;
                            }
                            $applicable++;

                            $key = $operateur->id.'|'.$taxe->id;
                            if ($existing->has($key)) {
                                $existing->get($key)
                                    ? $summary['ignorees'][self::IGNORE_CREANCE_SUPPRIMEE]++
                                    : $summary['deja_presentes']++;

                                continue;
                            }

                            $this->assignment->createAssessment($operateur, $taxe, $anneeFiscale);
                            $summary['creees']++;
                        }

                        if ($applicable === 0) {
                            $summary['ignorees'][self::IGNORE_AUCUNE_TAXE_APPLICABLE]++;
                        }
                    }
                });

            return $summary;
        });
    }
}
