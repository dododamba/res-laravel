<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\Exoneration;
use App\Models\TaxeOperateur;
use App\Services\AgentScopeService;
use App\Services\TaxCalculationService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class ExonerationApiController extends Controller
{
    use ApiResponse;

    public function __construct(
        protected TaxCalculationService $calculationService
    ) {}

    public function index(Request $request): JsonResponse
    {
        // SEC-003 : autorisation hors try/catch (un 403 ne doit pas être converti en 500/422).
        Gate::authorize('viewAny', Exoneration::class);

        $query = Exoneration::with(['taxeOperateur.taxe', 'taxeOperateur.operateur'])->latest('date_exoneration');
        app(AgentScopeService::class)->applyScope($query, Exoneration::class); // SEC-006 : périmètre (admins : tout)
        $exonerations = $query->paginate($request->input('per_page', 20));

        return $this->buildResponse(true, 'Liste des exonérations.', $exonerations);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('create', Exoneration::class);

        $validated = $request->validate([
            'taxe_operateur_id' => 'required|exists:taxe_operateurs,id',
            'motif' => 'required|string',
            'autorite' => 'required|string|max:255',
            'date_exoneration' => 'nullable|date',
            'montant_exonere' => 'required|numeric|min:1',
        ]);

        $taxeOp = TaxeOperateur::findOrFail($validated['taxe_operateur_id']);
        $uuid = (string) Str::uuid();

        // BE-018 : exonération et recalcul du solde de la créance dans une seule transaction.
        $exoneration = DB::transaction(function () use ($uuid, $taxeOp, $validated) {
            $exoneration = Exoneration::create([
                'id' => $uuid,
                'uuid' => $uuid,
                'taxe_operateur_id' => $taxeOp->id,
                'motif' => $validated['motif'],
                'autorite' => $validated['autorite'],
                'date_exoneration' => $validated['date_exoneration'] ?? now(),
                'montant_exonere' => $validated['montant_exonere'],
                'user_id' => auth()->id(),
                'agent_id' => auth()->user()?->agent?->id,
            ]);

            $this->calculationService->updateTaxeOperateurStatus($taxeOp);

            return $exoneration;
        });

        // BE-024 : 201 était passé en 4e position ($errors) → HTTP 200 et errors=201.
        return $this->buildResponse(true, 'Exonération accordée avec succès.', $exoneration, statusCode: 201);
    }
}
