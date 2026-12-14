<?php

namespace App\Services;

use App\Enums\OperateurStatut;
use App\Enums\PeriodiciteTaxe;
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
 *
 * DEC-051 (décision humaine) :
 * (a) seuls les opérateurs au statut soumis, contrôlé ou validé reçoivent une créance ; les opérateurs
 *     en brouillon ou rejetés sont exclus et comptés (operateur_brouillon, operateur_rejete) ; un statut
 *     hors énumération est exclu et compté à part (operateur_statut_inconnu) ;
 * (b) une créance supprimée pour l'exercice n'est pas recréée (creance_supprimee_pour_cet_exercice) ;
 * (c) seules les taxes de périodicité « annuelle » sont traitées ; les taxes mensuelles, trimestrielles et
 *     ponctuelles sont exclues (taxes_non_annuelles_exclues) ; une périodicité vide ou hors énumération
 *     n'est pas supposée annuelle : la taxe est exclue et comptée à part (taxes_periodicite_inconnue) ;
 * (d) les exonérations de l'exercice précédent ne sont pas reconduites : la créance est créée pleine.
 *
 * Unités des compteurs de « ignorees » : opérateurs pour operateur_*, et aucune_taxe_applicable ;
 * créances pour creance_supprimee_pour_cet_exercice ; taxes pour taxes_*.
 */
class AnnualTaxAssessmentService
{
    public const IGNORE_OPERATEUR_ARCHIVE = 'operateur_archive';

    public const IGNORE_AUCUNE_TAXE_APPLICABLE = 'aucune_taxe_applicable';

    public const IGNORE_CREANCE_SUPPRIMEE = 'creance_supprimee_pour_cet_exercice';

    public const IGNORE_OPERATEUR_BROUILLON = 'operateur_brouillon';

    public const IGNORE_OPERATEUR_REJETE = 'operateur_rejete';

    public const IGNORE_OPERATEUR_STATUT_INCONNU = 'operateur_statut_inconnu';

    public const IGNORE_TAXES_NON_ANNUELLES = 'taxes_non_annuelles_exclues';

    public const IGNORE_TAXES_PERIODICITE_INCONNUE = 'taxes_periodicite_inconnue';

    /** DEC-051 (a) : statuts d'opérateur qui reçoivent une créance. */
    private const STATUTS_ELIGIBLES = [
        OperateurStatut::SOUMIS->value,
        OperateurStatut::CONTROLE->value,
        OperateurStatut::VALIDE->value,
    ];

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
     *     ignorees: array<string, int>  clés IGNORE_* ; voir l'en-tête de classe pour les unités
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

        // Le verrou sérialise les exécutions pour un même exercice. L'index unique DB-023 (operateur, taxe,
        // exercice) protège en plus contre une création concurrente par un autre chemin (sync, encaissement,
        // ou cache de verrou non partagé) : la créance refusée est comptée « déjà présente » (BE-037).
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
            $taxesActives = Taxe::actif()->orderBy('ordre')->get();

            // DEC-051 (c) : valeur brute (le cast enum lèverait une erreur sur une valeur hors énumération).
            $periodicite = fn (Taxe $t) => PeriodiciteTaxe::tryFrom((string) $t->getRawOriginal('periodicite'));
            $taxes = $taxesActives->filter(fn (Taxe $t) => $periodicite($t) === PeriodiciteTaxe::ANNUELLE)->values();
            $taxesInconnues = $taxesActives->filter(fn (Taxe $t) => $periodicite($t) === null)->count();

            $operateurs = fn () => Operateur::query()->withoutGlobalScope(UserRecordFilterScope::class);

            $summary = [
                'annee_fiscale' => $anneeFiscale,
                'taxes_actives' => $taxesActives->count(),
                'operateurs_examines' => 0,
                'creees' => 0,
                'deja_presentes' => 0,
                'ignorees' => [
                    self::IGNORE_OPERATEUR_ARCHIVE => Operateur::onlyTrashed()
                        ->withoutGlobalScope(UserRecordFilterScope::class)->count(),
                    self::IGNORE_OPERATEUR_BROUILLON => $operateurs()->where('statut', OperateurStatut::BROUILLON->value)->count(),
                    self::IGNORE_OPERATEUR_REJETE => $operateurs()->where('statut', OperateurStatut::REJETE->value)->count(),
                    self::IGNORE_OPERATEUR_STATUT_INCONNU => $operateurs()->where(fn ($q) => $q
                        ->whereNull('statut')
                        ->orWhereNotIn('statut', array_merge(self::STATUTS_ELIGIBLES, [
                            OperateurStatut::BROUILLON->value, OperateurStatut::REJETE->value,
                        ])))->count(),
                    self::IGNORE_AUCUNE_TAXE_APPLICABLE => 0,
                    self::IGNORE_CREANCE_SUPPRIMEE => 0,
                    self::IGNORE_TAXES_NON_ANNUELLES => $taxesActives->count() - $taxes->count() - $taxesInconnues,
                    self::IGNORE_TAXES_PERIODICITE_INCONNUE => $taxesInconnues,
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

            $operateurs() // action communale : tout le territoire
                ->whereIn('statut', self::STATUTS_ELIGIBLES) // DEC-051 (a)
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

                            if ($this->assignment->createAssessmentIfAbsent($operateur, $taxe, $anneeFiscale)) {
                                $summary['creees']++;
                            } else {
                                $summary['deja_presentes']++; // BE-037 : créée entre-temps (index DB-023)
                            }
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
