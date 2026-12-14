<?php

namespace App\Http\Controllers;

use App\Models\Recensement;
use App\Models\Maison;
use App\Models\Operateur;
use App\Models\Agent;
use App\Models\Affectation;
use App\Models\AuditLog;
use App\Models\Campagne;
use App\Models\TaxeOperateur;
use App\Models\Parameters\Quartier;
use App\Services\AgentScopeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

class DashboardController extends Controller
{
    /** Génération courante du cache des statistiques (incrémentée par purgeCache). */
    private const STATS_GENERATION_KEY = 'dashboard.stats.generation';

    /**
     * Affiche le tableau de bord d'administration global de recensement.
     */
    public function index()
    {
        // On met en cache les statistiques complexes pendant 15 minutes (900 secondes)
        // afin de garantir des temps de chargement ultra-rapides sous Metronic.
        // BE-010 : les requêtes ci-dessous sont filtrées par le périmètre de l'utilisateur
        // (UserRecordFilterScope) : la clé de cache doit donc dépendre de ce périmètre.
        $stats = Cache::remember($this->statsCacheKey(), 900, function () {
            
            // 1. Agrégations de données démographiques complexes déportées côté SQL
            $menagesAgreges = Recensement::query()
                ->selectRaw('
                    COUNT(id) as total_menages,
                    SUM(nombre_personnes) as total_population,
                    SUM(nombre_hommes) as total_hommes,
                    SUM(nombre_femmes) as total_femmes,
                    SUM(nombre_enfants) as total_enfants,
                    SUM(nombre_jeunes) as total_jeunes,
                    SUM(nombre_handicapes) as total_handicapes
                ')
                ->first();

            // 2. Décomptes d'enquêtes par sujets métiers
            $totalHabitations = Maison::count();
            $totalEntreprises = Operateur::count();
            $totalAgentsActifs = Agent::where('statut', 'actif')->count();

            // 3. Répartition démographique par genres
            $hommeRatio = 0;
            $femmeRatio = 0;
            $totalPop = (int)($menagesAgreges->total_population ?? 0);
            
            if ($totalPop > 0) {
                $hommeRatio = round((($menagesAgreges->total_hommes ?? 0) / $totalPop) * 100, 1);
                $femmeRatio = round((($menagesAgreges->total_femmes ?? 0) / $totalPop) * 100, 1);
            }

            return [
                'total_menages' => $menagesAgreges->total_menages ?? 0,
                'total_population' => $totalPop,
                'total_hommes' => $menagesAgreges->total_hommes ?? 0,
                'total_femmes' => $menagesAgreges->total_femmes ?? 0,
                'total_enfants' => $menagesAgreges->total_enfants ?? 0,
                'total_jeunes' => $menagesAgreges->total_jeunes ?? 0,
                'total_handicapes' => $menagesAgreges->total_handicapes ?? 0,
                'total_habitations' => $totalHabitations,
                'total_entreprises' => $totalEntreprises,
                'total_agents_actifs' => $totalAgentsActifs,
                'homme_ratio' => $hommeRatio,
                'femme_ratio' => $femmeRatio,
            ];
        });

        // 4. Statistiques d'enquêtes récentes (sans cache pour l'interactivité en direct)
        $recentRecensements = Recensement::query()
            ->with(['quartier', 'carre', 'enqueteur.personne'])
            ->latest()
            ->limit(5)
            ->get();

        $recentMaisons = Maison::query()
            ->with(['carre', 'enqueteur.personne'])
            ->latest()
            ->limit(5)
            ->get();

        // 5. Statistiques financières de fiscalité municipale
        $anneeCourante = date('Y');
        $montantAttendu = (float) \App\Models\TaxeOperateur::where('annee_fiscale', $anneeCourante)->sum('montant_attendu');
        $montantEncaisse = (float) \App\Models\TaxeOperateur::where('annee_fiscale', $anneeCourante)->sum('montant_paye');
        $montantRestant = (float) \App\Models\TaxeOperateur::where('annee_fiscale', $anneeCourante)->sum('reste_a_payer');
        $tauxRecouvrement = $montantAttendu > 0 ? round(($montantEncaisse / $montantAttendu) * 100, 1) : 0.0;

        $fiscalStats = [
            'montant_attendu' => $montantAttendu,
            'montant_encaisse' => $montantEncaisse,
            'montant_restant' => $montantRestant,
            'taux_recouvrement' => $tauxRecouvrement,
        ];

        // 6. Espace « Mon travail » centré sur l'utilisateur connecté (zéro donnée fictive)
        $user = Auth::user();
        $agent = $user ? Agent::with(['fonction', 'personne'])->where('user_id', $user->id)->first() : null;
        $isSuperviseur = $user && $user->hasRole(['ROLE_SUPER_ADMIN', 'ROLE_ADMIN', 'ROLE_SUPERVISEUR', 'ROLE_CONTROLEUR']);
        $primaryRole = $user ? $user->roles()->first() : null;

        $campagneActive = Campagne::where('statut', 'ouverte')->first() ?: Campagne::latest()->first();

        $affectationQuery = Affectation::with(['quartier', 'carre', 'secteur', 'campagne', 'fonction'])
            ->whereIn('statut', ['actif', 'Active', 'active'])
            ->latest();

        $agentAffectation = $agent
            ? (clone $affectationQuery)->where('agent_id', $agent->id)->first()
            : null;

        $pendingHabitats = Maison::whereIn('statut', ['brouillon', 'en_attente', 'en_cours'])->count();
        $pendingMenages = Recensement::whereIn('statut', ['brouillon', 'en_attente', 'en_cours'])->count();
        $pendingOperateurs = Operateur::whereIn('statut', ['brouillon', 'en_attente', 'en_cours'])->count();
        $taxesARecouvrer = TaxeOperateur::where('annee_fiscale', $anneeCourante)
            ->whereIn('statut', ['A payer', 'Partiellement payé', 'En retard'])
            ->count();

        $recentAuditLogs = ($user && ($isSuperviseur || $user->can('AUDIT_VIEW')))
            ? AuditLog::latest()->limit(4)->get()
            : collect();

        $monTravail = [
            'is_superviseur' => $isSuperviseur,
            'role_label' => $primaryRole?->name ?? ($isSuperviseur ? 'Supervision communale' : 'Agent de collecte'),
            'campagne' => $campagneActive,
            'agent' => $agent,
            'affectation' => $agentAffectation,
            'affectations_actives' => $affectationQuery->count(),
            'quartiers_actifs' => Quartier::count(),
            'pending_habitats' => $pendingHabitats,
            'pending_menages' => $pendingMenages,
            'pending_operateurs' => $pendingOperateurs,
            'taxes_a_recouvrer' => $taxesARecouvrer,
            'recent_audit' => $recentAuditLogs,
        ];

        return view('dashboard.index', [
            'stats' => $stats,
            'fiscalStats' => $fiscalStats,
            'recentRecensements' => $recentRecensements,
            'recentMaisons' => $recentMaisons,
            'monTravail' => $monTravail,
        ]);
    }

    /**
     * Force la purge manuelle des caches statistiques du tableau de bord.
     */
    public function purgeCache()
    {
        // BE-010 : une clé par périmètre ; on invalide toutes les clés en changeant de génération.
        Cache::forever(self::STATS_GENERATION_KEY, (int) Cache::get(self::STATS_GENERATION_KEY, 0) + 1);

        return redirect()
            ->route('dashboard')
            ->with('success', 'Le cache des statistiques du tableau de bord a été purgé avec succès.');
    }

    /**
     * Clé de cache des statistiques du tableau de bord, propre au périmètre de l'utilisateur
     * connecté : « global » pour un administrateur (aucun filtre), sinon empreinte des
     * quartiers et carrés autorisés (deux agents de même zone partagent le même cache).
     */
    private function statsCacheKey(): string
    {
        $scope = app(AgentScopeService::class);
        $user = Auth::user();
        $prefix = 'dashboard.stats.g'.(int) Cache::get(self::STATS_GENERATION_KEY, 0);

        if (! $user) {
            return $prefix.'.guest';
        }

        if ($scope->isAdmin($user)) {
            return $prefix.'.global';
        }

        $quartiers = $scope->getAuthorizedQuartierIds($user) ?? [];
        $carres = $scope->getAuthorizedCarreIds($user) ?? [];
        sort($quartiers);
        sort($carres);

        return $prefix.'.scope.'.sha1(json_encode(['q' => array_values($quartiers), 'c' => array_values($carres)]));
    }
}
