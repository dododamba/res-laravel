<?php

namespace App\Services;

use App\Enums\ModePaiement;
use App\Enums\TaxeStatut;
use App\Models\AuditLog;
use App\Models\HistoriquePaiement;
use App\Models\Operateur;
use App\Models\PaiementTaxe;
use App\Models\Taxe;
use App\Models\TaxeOperateur;
use App\Models\User;
use App\Services\Authorization\RecordWriteAuthorization;
use App\Services\Authorization\WriteDeniedException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * TaxPaymentService
 *
 * Service dédié à l'enregistrement des paiements de taxes par les agents mobiles.
 * Règles fondamentales :
 *   1. Le montant restant DÛ est TOUJOURS recalculé côté serveur (le mobile ne décide jamais).
 *   2. L'UUID généré par le mobile est la clé d'idempotence (rejeu sans doublon).
 *   3. L'agent ne peut encaisser que dans sa zone d'affectation active.
 */
class TaxPaymentService
{
    public function __construct(
        protected TaxCalculationService $calculationService,
        protected TaxAssignmentService $assignmentService,
        protected RecordWriteAuthorization $writeAuthorization
    ) {}

    /**
     * Enregistre un paiement mobile avec idempotence, validation d'affectation et traçabilité GPS.
     *
     * SEC-005 : l'encaisseur est TOUJOURS l'utilisateur authentifié ($actor, à défaut auth()) ;
     * `agent_id` éventuellement transmis par le client est ignoré. L'opérateur doit être dans le
     * périmètre de l'encaisseur (RecordWriteAuthorization::canCollectFor), sinon 403 forbidden.
     *
     * @param  array  $data  Données validées transmises par l'API
     *
     * @throws ValidationException
     * @throws WriteDeniedException
     */
    public function recordMobilePayment(array $data, ?User $actor = null): PaiementTaxe
    {
        $actor ??= auth()->user();
        unset($data['agent_id']);

        // BE-009 : mode de paiement contrôlé contre l'énumération (avant : ValueError → 500 à
        // l'enregistrement). Couvre /tax-payments et chaque paiement de /tax-payments/sync.
        if (! is_string($data['mode_paiement'] ?? null) || ModePaiement::tryFrom($data['mode_paiement']) === null) {
            throw ValidationException::withMessages([
                'mode_paiement' => ['Mode de paiement inconnu. Valeurs acceptées : '.implode(', ', array_column(ModePaiement::cases(), 'value')).'.'],
            ]);
        }

        return DB::transaction(function () use ($data, $actor) {

            // ─── Idempotence : rejeu sans doublon ────────────────────────────
            $clientUuid = $data['uuid'] ?? null;
            if ($clientUuid) {
                $existing = PaiementTaxe::where('uuid', $clientUuid)->first();
                if ($existing) {
                    // SEC-029 : le reçu d'un paiement déjà accepté n'est renvoyé qu'à son encaisseur
                    // ou à un utilisateur dont le périmètre couvre l'opérateur (sinon 403, rien écrit).
                    $this->authorizeReplay($existing, $actor);

                    Log::info('[TaxPaymentService] Idempotence: paiement déjà enregistré.', [
                        'uuid' => $clientUuid,
                        'numero_recu' => $existing->numero_recu,
                    ]);

                    return $existing;
                }
            }

            // ─── Créance exacte (BE-002, contrat §3.9-3.10, DEC-012) ─────────
            // Plus aucune imputation devinée : ni recherche par libellé, ni « première taxe active »,
            // ni création d'affectation au moment du paiement. Créance absente, introuvable,
            // supprimée ou incohérente → 422 validation_failed (errors.taxe_operateur_id).
            $taxeOp = $this->resolveExactAssessment($data, $actor);

            // Règle : une taxe déjà soldée ne peut être payée de nouveau
            if ($taxeOp->statut === TaxeStatut::SOLDE) {
                throw ValidationException::withMessages([
                    'taxe_operateur_id' => 'Cette taxe est déjà intégralement soldée.',
                ]);
            }

            // ─── Zone de l'encaisseur (SEC-005) ──────────────────────────────
            // Périmètre = affectations actives (statut + dates) ; affectation au carré → ce carré,
            // au quartier → tout le quartier. Administrateurs : sans restriction.
            // SEC-029 : contrôle fait dans resolveExactAssessment(), AVANT tout contrôle révélant
            // l'état de la créance (supprimée, opérateur incohérent, soldée).
            $agent = $actor?->agent;

            // ─── Validation du montant côté serveur ──────────────────────────
            $montant = (float) ($data['montant'] ?? 0);
            if ($montant <= 0) {
                throw ValidationException::withMessages([
                    'montant' => 'Le montant du paiement doit être supérieur à 0 FCFA.',
                ]);
            }

            // Le mobile peut proposer un montant supérieur au reste dû ;
            // On plafonne au reste réel pour éviter tout sur-paiement.
            $resteServeur = (float) $taxeOp->reste_a_payer;
            if ($montant > $resteServeur && $resteServeur > 0) {
                $montant = $resteServeur;
                Log::warning('[TaxPaymentService] Montant plafonné au reste dû.', [
                    'montant_mobile' => $data['montant'],
                    'montant_plafonne' => $montant,
                    'taxe_operateur_id' => $taxeOp->id,
                ]);
            }

            // ─── Génération du numéro de reçu ────────────────────────────────
            $numeroRecu = $data['numero_recu'] ?? null;
            if (! $numeroRecu || PaiementTaxe::where('numero_recu', $numeroRecu)->exists()) {
                $numeroRecu = 'MOB-'.date('Ymd').'-'.strtoupper(Str::random(8));
            }

            $uuid = $clientUuid ?: (string) Str::uuid();

            $lat = $data['latitude'] ?? $data['gps_latitude'] ?? null;
            $lng = $data['longitude'] ?? $data['gps_longitude'] ?? null;
            $acc = $data['precision_gps'] ?? $data['gps_accuracy'] ?? null;
            $alt = $data['altitude'] ?? $data['gps_altitude'] ?? null;
            // BE-041 / DEC-069 : période = exercice de la créance imputée (jamais l'année du jour).
            $per = $this->periodOfAssessment($data, $taxeOp);
            $dev = $data['device_id'] ?? null;

            // ─── Création du paiement ─────────────────────────────────────────
            $paiement = PaiementTaxe::create([
                'id' => $uuid,
                'uuid' => $uuid,
                'taxe_operateur_id' => $taxeOp->id,
                'date_paiement' => $data['date_paiement'] ?? now(),
                'montant' => $montant,
                'mode_paiement' => $data['mode_paiement'] ?? 'Espèces',
                'reference' => $data['reference'] ?? null,
                'numero_recu' => $numeroRecu,
                'agent_id' => $agent?->id, // SEC-005 : agent du jeton, jamais celui du client
                'user_id' => $actor?->getKey() ?? $data['user_id'] ?? null,
                'observation' => $data['observation'] ?? null,
                'signature_agent' => $data['signature_agent'] ?? null,
                'signature_client' => $data['signature_client'] ?? null,
                'statut' => 'valide',
                // Champs GPS & Période (nommage officiel base de données)
                'gps_latitude' => $lat,
                'gps_longitude' => $lng,
                'gps_altitude' => $alt,
                'gps_accuracy' => $acc,
                'periode' => $per,
                'device_id' => $dev,
            ]);

            // ─── Justificatif base64 (photo de reçu papier) ──────────────────
            if (! empty($data['justificatif_base64'])) {
                try {
                    $imageData = base64_decode(preg_replace('/^data:image\/\w+;base64,/', '', $data['justificatif_base64']));
                    $tmpPath = sys_get_temp_dir().'/receipt_'.$uuid.'.jpg';
                    file_put_contents($tmpPath, $imageData);
                    $paiement->addMedia($tmpPath)
                        ->usingName('recu_'.$paiement->numero_recu)
                        ->toMediaCollection('justificatifs_paiement');
                } catch (\Throwable $e) {
                    Log::warning('[TaxPaymentService] Échec upload justificatif base64.', [
                        'uuid' => $uuid,
                        'error' => $e->getMessage(),
                    ]);
                    // Non-bloquant : le paiement est créé même si la photo échoue
                }
            }

            // ─── Recalcul serveur du statut de la taxe ───────────────────────
            $this->calculationService->updateTaxeOperateurStatus($taxeOp);

            // ─── Traçabilité : historique de paiement ────────────────────────
            HistoriquePaiement::create([
                'taxe_operateur_id' => $taxeOp->id,
                'paiement_id' => $paiement->id,
                'action' => 'encaissement_mobile',
                'details' => [
                    'numero_recu' => $paiement->numero_recu,
                    'montant' => $paiement->montant,
                    'mode_paiement' => is_object($paiement->mode_paiement)
                        ? $paiement->mode_paiement->value
                        : $paiement->mode_paiement,
                    'reference' => $paiement->reference,
                    'nouveau_reste' => $taxeOp->reste_a_payer,
                    'nouveau_statut' => $taxeOp->statut->label(),
                    'gps' => [
                        'lat' => $paiement->latitude,
                        'lng' => $paiement->longitude,
                    ],
                    'source' => 'mobile',
                ],
                'user_identifier' => auth()->check() ? auth()->user()->email : ($agent?->personne?->email ?? 'mobile_agent'),
            ]);

            // ─── Log d'audit système ──────────────────────────────────────────
            AuditLog::create([
                'id' => (string) Str::uuid(),
                'user_identifier' => auth()->check() ? auth()->user()->email : 'mobile_agent',
                'action' => 'ENCAISSEMENT_TAXE_MOBILE',
                'object_class' => PaiementTaxe::class,
                'object_id' => $paiement->id,
                'data_before' => null,
                'data_after' => [
                    'numero_recu' => $paiement->numero_recu,
                    'montant' => $paiement->montant,
                    'taxe' => $taxeOp->taxe?->nom,
                    'operateur' => $taxeOp->operateur?->nom_entreprise ?? $taxeOp->operateur?->nom_commercial,
                    'periode' => $paiement->periode_fiscale,
                    'gps' => [
                        'lat' => $paiement->latitude,
                        'lng' => $paiement->longitude,
                    ],
                ],
                'result' => 'success',
            ]);

            Log::info('[TaxPaymentService] Paiement mobile enregistré.', [
                'uuid' => $paiement->uuid,
                'numero_recu' => $paiement->numero_recu,
                'montant' => $paiement->montant,
                'statut' => $taxeOp->statut->label(),
            ]);

            return $paiement;
        });
    }

    /**
     * BE-002 : retrouve la créance désignée exactement par le paiement (contrat gelé §3.9).
     *
     *   - soit `taxe_operateur_id` = id de la créance (aucun repli si introuvable) ;
     *   - soit le couple `operateur_id` (id ou uuid) + `selected_tax_type_id` (id exact de la taxe
     *     du catalogue), pour l'exercice `periode_fiscale` à défaut l'année civile courante (DEC-032).
     *
     * La créance doit déjà exister : aucune affectation n'est créée ici. `taxe_code`, `taxe_nom`
     * (libellés) ne servent plus à imputer un paiement.
     *
     * @throws ValidationException
     * @throws WriteDeniedException
     */
    private function resolveExactAssessment(array $data, ?User $actor): TaxeOperateur
    {
        $refus = fn (string $message) => ValidationException::withMessages(['taxe_operateur_id' => [$message]]);

        $taxeOpId = $data['taxe_operateur_id'] ?? null;
        $operateurId = $data['operateur_id'] ?? null;

        if (! in_array($taxeOpId, [null, '', 0, '0'], true)) {
            if (! is_scalar($taxeOpId)) {
                throw $refus('Identifiant de créance invalide.');
            }

            $taxeOp = TaxeOperateur::withTrashed()->with('taxe')->lockForUpdate()->find((string) $taxeOpId);
            if (! $taxeOp) {
                throw $refus('Créance introuvable : le paiement doit désigner une créance existante (taxe_operateur_id).');
            }
            $this->loadOperateurWithArchived($taxeOp);
            // SEC-029 : zone de l'encaisseur d'abord — hors périmètre, la réponse est 403 quel que soit
            // l'état de la créance (encaissable, soldée, supprimée) ou l'opérateur transmis.
            $this->writeAuthorization->canCollectFor($actor, $taxeOp->operateur)->throwIfDenied();

            if ($taxeOp->trashed()) {
                // BE-037 / DEC-051 b : créance supprimée → non encaissable.
                throw $refus('Cette créance a été supprimée : aucun encaissement n\'est possible.');
            }

            // Opérateur transmis en plus de la créance : il doit être celui de la créance.
            if (! in_array($operateurId, [null, ''], true)
                && ! in_array((string) $operateurId, array_filter([(string) $taxeOp->operateur_id, (string) $taxeOp->operateur?->uuid]), true)) {
                throw $refus('La créance désignée n\'appartient pas à l\'opérateur indiqué.');
            }

            return $taxeOp;
        }

        $taxeId = $data['selected_tax_type_id'] ?? null;
        if (in_array($operateurId, [null, ''], true) || in_array($taxeId, [null, ''], true)) {
            throw $refus('Créance non identifiée : transmettre taxe_operateur_id, ou operateur_id et selected_tax_type_id (identifiant exact de la taxe).');
        }

        // BE-042 / DEC-062 : opérateur archivé compris — son arriéré reste encaissable, mêmes règles.
        $operateur = Operateur::withTrashed()
            ->where(fn ($q) => $q->where('id', $operateurId)->orWhere('uuid', $operateurId))
            ->first();
        if (! $operateur) {
            throw $refus('Opérateur introuvable : impossible d\'identifier la créance.');
        }

        // SEC-005 : contrôle de zone avant de révéler l'existence ou non d'une créance.
        $this->writeAuthorization->canCollectFor($actor, $operateur)->throwIfDenied();

        $taxe = Taxe::find((string) $taxeId);
        if (! $taxe) {
            throw $refus('Taxe inconnue : selected_tax_type_id doit être l\'identifiant exact d\'une taxe du catalogue.');
        }

        $anneeFiscale = (int) ($data['periode_fiscale'] ?? TaxAssignmentService::currentFiscalYear());
        $taxeOp = $this->assignmentService->findAssessment($operateur, $taxe, $anneeFiscale);

        if (! $taxeOp) {
            throw $refus('Aucune créance de cette taxe pour cet opérateur sur l\'exercice '.$anneeFiscale.' : aucun encaissement n\'est possible.');
        }
        if ($taxeOp->trashed()) {
            // BE-037 / DEC-051 b : créance de l'exercice supprimée → ni recréée, ni encaissable.
            throw $refus('La créance de cette taxe pour l\'exercice '.$anneeFiscale.' a été supprimée : aucun encaissement n\'est possible.');
        }

        return TaxeOperateur::with('taxe')->lockForUpdate()->findOrFail($taxeOp->id)->setRelation('operateur', $operateur);
    }

    /**
     * BE-041 / DEC-069 : période enregistrée du paiement (colonne `periode`, reprise dans l'audit).
     * C'est l'exercice de la créance imputée ; une période transmise du même exercice (même année en
     * tête : « 2025 », ou plus fine « 2025-T1 ») est conservée telle quelle ; une période d'une autre
     * année → 422 validation_failed (errors.periode_fiscale), rien n'est écrit.
     * Créance sans exercice connu : comportement antérieur (période transmise, à défaut année du jour).
     *
     * @throws ValidationException
     */
    private function periodOfAssessment(array $data, TaxeOperateur $taxeOp): string
    {
        $transmise = $data['periode_fiscale'] ?? $data['periode'] ?? null;
        $transmise = is_scalar($transmise) ? trim((string) $transmise) : '';
        $exercice = (int) $taxeOp->annee_fiscale;

        if ($exercice <= 0) {
            return $transmise !== '' ? $transmise : date('Y');
        }

        if ($transmise === '') {
            return (string) $exercice;
        }

        if ((int) $transmise !== $exercice) {
            throw ValidationException::withMessages([
                'periode_fiscale' => ['La période fiscale transmise ('.$transmise.') ne correspond pas à l\'exercice '.$exercice.' de la créance désignée.'],
            ]);
        }

        return $transmise;
    }

    /**
     * BE-042 / DEC-062 : opérateur de la créance, ARCHIVÉ compris (la relation `operateur` l'ignore par
     * défaut : l'agent recevait 403 et l'audit perdait le nom). Le filtre de périmètre du modèle
     * (UserRecordFilterScope) reste appliqué ; opérateur introuvable → relation nulle → 403 pour un agent.
     */
    private function loadOperateurWithArchived(TaxeOperateur $taxeOp): TaxeOperateur
    {
        return $taxeOp->setRelation('operateur', $taxeOp->operateur()->withTrashed()->first());
    }

    /**
     * SEC-029 : rejeu d'un uuid de paiement déjà accepté. Aucune écriture dans tous les cas ; le paiement
     * existant (reçu, montant, reste dû) n'est renvoyé qu'à son encaisseur d'origine (il détient déjà le
     * reçu ; sa file hors ligne doit pouvoir se vider même si son affectation a changé depuis) ou à un
     * utilisateur dont le périmètre couvre l'opérateur de la créance (administrateurs compris).
     *
     * @throws WriteDeniedException
     */
    private function authorizeReplay(PaiementTaxe $existing, ?User $actor): void
    {
        if ($actor && $existing->user_id !== null && (string) $existing->user_id === (string) $actor->getKey()) {
            return;
        }

        $taxeOp = TaxeOperateur::withTrashed()->find($existing->taxe_operateur_id);
        $operateur = $taxeOp ? $this->loadOperateurWithArchived($taxeOp)->operateur : null;

        $this->writeAuthorization->canCollectFor($actor, $operateur)->throwIfDenied();
    }

    /**
     * Traite un lot de paiements en attente (sync batch depuis le mobile).
     *
     * @param  array  $payments  Tableau de données de paiements
     * @return array ['synced' => [...], 'errors' => [...]]
     */
    public function processBatch(array $payments, ?string $userId = null, ?User $actor = null): array
    {
        $actor ??= auth()->user();
        $synced = [];
        $errors = [];

        foreach ($payments as $paymentData) {
            try {
                if ($userId) {
                    $paymentData['user_id'] = $userId;
                }
                $paiement = $this->recordMobilePayment($paymentData, $actor);
                $synced[] = [
                    'uuid' => $paiement->uuid,
                    'numero_recu' => $paiement->numero_recu,
                    'statut' => 'synced',
                ];
            } catch (\Throwable $e) {
                Log::error('[TaxPaymentService] Erreur batch.', [
                    'uuid' => $paymentData['uuid'] ?? null,
                    'error' => $e->getMessage(),
                ]);
                $errors[] = [
                    'uuid' => $paymentData['uuid'] ?? null,
                    // Contrat §3.10 : code machine par paiement (SEC-005).
                    'code' => match (true) {
                        $e instanceof WriteDeniedException => $e->decision->apiCode(),
                        $e instanceof ValidationException => 'validation_failed',
                        default => 'server_error',
                    },
                    // BE-007 : message métier (validation, périmètre) seulement, jamais de SQL ni de trace.
                    'message' => $e instanceof ValidationException || $e instanceof WriteDeniedException
                        ? $e->getMessage()
                        : 'Erreur technique lors de l\'enregistrement du paiement.',
                ];
            }
        }

        return compact('synced', 'errors');
    }
}
