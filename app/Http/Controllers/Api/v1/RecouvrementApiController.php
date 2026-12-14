<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\Recouvrement;
use App\Services\AgentScopeService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class RecouvrementApiController extends Controller
{
    use ApiResponse;

    public function index(Request $request): JsonResponse
    {
        $query = Recouvrement::with(['taxeOperateur.taxe', 'taxeOperateur.operateur', 'agent.personne'])->latest('date_relance');
        app(AgentScopeService::class)->applyScope($query, Recouvrement::class); // SEC-006 : périmètre (admins : tout)
        $recouvrements = $query->paginate($request->input('per_page', 20));

        return $this->buildResponse(true, 'Liste des recouvrements.', $recouvrements);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'taxe_operateur_id' => 'required|exists:taxe_operateurs,id',
            'commentaires' => 'required|string',
            'statut' => 'required|string',
            'date_relance' => 'nullable|date',
            'prochaine_relance' => 'nullable|date',
        ]);

        $uuid = (string) Str::uuid();
        $recouvrement = Recouvrement::create(array_merge($validated, [
            'id' => $uuid,
            'uuid' => $uuid,
            'date_relance' => $validated['date_relance'] ?? now(),
            'user_id' => auth()->id(),
            'agent_id' => auth()->user()?->agent?->id,
        ]));

        return $this->buildResponse(true, 'Relance de recouvrement créée.', $recouvrement, 201);
    }
}
