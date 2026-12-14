<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\Exoneration;
use App\Models\Operateur;
use App\Models\PaiementTaxe;
use App\Models\TaxeOperateur;
use App\Services\AgentScopeService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FiscalDashboardApiController extends Controller
{
    use ApiResponse;

    public function getDashboardStats(Request $request): JsonResponse
    {
        $annee = $request->input('annee', date('Y'));

        // SEC-006 : tous les totaux sont restreints au périmètre de l'appelant (admins : commune entière).
        $scope = app(AgentScopeService::class);
        $scoped = fn (string $model) => $scope->applyScope($model::query(), $model);

        $montantAttendu = (float) $scoped(TaxeOperateur::class)->where('annee_fiscale', $annee)->sum('montant_attendu');
        $montantEncaisse = (float) $scoped(TaxeOperateur::class)->where('annee_fiscale', $annee)->sum('montant_paye');
        $montantRestant = (float) $scoped(TaxeOperateur::class)->where('annee_fiscale', $annee)->sum('reste_a_payer');
        $tauxRecouvrement = $montantAttendu > 0 ? round(($montantEncaisse / $montantAttendu) * 100, 2) : 100.0;

        $totalOperateurs = $scoped(Operateur::class)->count();
        $operateursAJour = $scoped(Operateur::class)->whereHas('taxesAffectees', function ($q) use ($annee) {
            $q->where('annee_fiscale', $annee);
        })->whereDoesntHave('taxesAffectees', function ($q) use ($annee) {
            $q->where('annee_fiscale', $annee)->where('reste_a_payer', '>', 0);
        })->count();

        $operateursEnRetard = $scoped(Operateur::class)->whereHas('taxesAffectees', function ($q) use ($annee) {
            $q->where('annee_fiscale', $annee)->where('statut', 'En retard');
        })->count();

        $paiementsAujourdhui = (float) $scoped(PaiementTaxe::class)->whereDate('date_paiement', today())->sum('montant');
        $paiementsCeMois = (float) $scoped(PaiementTaxe::class)->whereYear('date_paiement', $annee)->whereMonth('date_paiement', now()->month)->sum('montant');
        $totalExonerations = (float) $scoped(Exoneration::class)->whereYear('date_exoneration', $annee)->sum('montant_exonere');

        return $this->buildResponse(
            success: true,
            message: 'Statistiques fiscales récupérées avec succès.',
            data: [
                'annee' => (int) $annee,
                'montant_attendu' => $montantAttendu,
                'montant_encaisse' => $montantEncaisse,
                'montant_restant' => $montantRestant,
                'taux_recouvrement' => $tauxRecouvrement,
                'total_operateurs' => $totalOperateurs,
                'operateurs_a_jour' => $operateursAJour,
                'operateurs_en_retard' => $operateursEnRetard,
                'paiements_aujourdhui' => $paiementsAujourdhui,
                'paiements_ce_mois' => $paiementsCeMois,
                'total_exonerations' => $totalExonerations,
            ]
        );
    }
}
