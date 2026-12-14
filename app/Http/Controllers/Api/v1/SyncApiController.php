<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\Maison;
use App\Models\Operateur;
use App\Models\Recensement;
use App\Services\AgentScopeService;
use App\Services\Sync\SyncPushService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SyncApiController extends Controller
{
    use ApiResponse; // Fournit buildResponse()

    protected AgentScopeService $scopeService;

    public function __construct(AgentScopeService $scopeService)
    {
        $this->scopeService = $scopeService;
    }

    /**
     * API Endpoint : PUSH — réception des fiches collectées hors ligne (contrat gelé §3.6).
     *
     * Toujours 200 dès que la requête est authentifiée et bien formée : le sort de chaque fiche est
     * dans `data.results[]` (accepted | incomplete | rejected | conflict). 422 si aucune liste.
     * Logique métier : App\Services\Sync\SyncPushService (a05).
     */
    public function push(Request $request, SyncPushService $sync): JsonResponse
    {
        $lists = $sync->extractLists($request->json()->all());

        return $this->buildResponse(
            success: true,
            message: 'Synchronisation traitée.',
            data: $sync->push($request->user(), $lists),
        );
    }

    /**
     * API Endpoint : PULL (Téléchargement de mises à jour de fiches d'enquêtes récentes pour synchronisation bidirectionnelle)
     */
    public function pull(Request $request): JsonResponse
    {
        $request->validate([
            'last_sync_timestamp' => 'required|integer', // Horodatage UNIX de la dernière synchro
        ]);

        $lastSync = date('Y-m-d H:i:s', $request->input('last_sync_timestamp'));

        $user = auth()->user();
        $isAdmin = $user && $user->hasRole(['ROLE_ADMIN', 'ROLE_SUPER_ADMIN']);
        $agent = $user ? $user->agent : null;
        $agentId = $agent ? $agent->id : null;

        $recensementsQuery = Recensement::where('updated_at', '>=', $lastSync);
        $maisonsQuery = Maison::where('updated_at', '>=', $lastSync);
        $operateursQuery = Operateur::where('updated_at', '>=', $lastSync);

        $this->scopeService->applyScope($recensementsQuery, Recensement::class, $user);
        $this->scopeService->applyScope($maisonsQuery, Maison::class, $user);
        $this->scopeService->applyScope($operateursQuery, Operateur::class, $user);

        $recensements = $recensementsQuery->get();
        $maisons = $maisonsQuery->get();
        $operateurs = $operateursQuery->get();

        return $this->buildResponse(
            success: true,
            message: 'Données de synchronisation récupérées avec succès.',
            data: [
                'recensements' => $recensements,
                'maisons' => $maisons,
                'operateurs' => $operateurs,
                'server_timestamp' => now()->timestamp,
            ]
        );
    }
}
