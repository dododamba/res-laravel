<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\Affectation;
use App\Models\Agent;
use App\Services\AssignmentService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Affectations (AFF-001). Routes /admin/* réservées aux administrateurs (middleware admin.api) ;
 * /me/* ne renvoie que les affectations du porteur du jeton, sans identifiant accepté.
 */
class AssignmentApiController extends Controller
{
    use ApiResponse;

    private const RELATIONS = ['agent.personne', 'fonction', 'quartier', 'carre.quartier', 'campagne', 'auteur'];

    public function __construct(private readonly AssignmentService $service) {}

    public function mine(Request $request): JsonResponse
    {
        return $this->buildResponse(true, 'Affectations récupérées avec succès.', $this->service->forMobile($request->user()));
    }

    public function myActive(Request $request): JsonResponse
    {
        $data = $this->service->forMobile($request->user());

        return $this->buildResponse(true, $data['active'] ? 'Affectation active récupérée.' : 'Aucune affectation active.', $data['active']);
    }

    public function index(Request $request): JsonResponse
    {
        $request->validate(self::filterRules() + ['per_page' => 'nullable|integer|min:1|max:100']);
        $page = self::filter($this->service->visibleQuery($request->user()), $request)->with(self::RELATIONS)
            ->orderByDesc('date_debut')->orderBy('id')->paginate($request->integer('per_page', 20));

        return $this->buildResponse(true, 'Affectations récupérées.', $page->getCollection()->map(fn ($a) => $this->item($a))->all(), [], 200, [
            'total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'last_page' => $page->lastPage(),
        ]);
    }

    public function show(string $id): JsonResponse
    {
        return $this->buildResponse(true, "Détail de l'affectation.", $this->item(Affectation::with(self::RELATIONS)->findOrFail($id)));
    }

    public function forAgent(string $agentId): JsonResponse
    {
        $liste = Agent::withTrashed()->findOrFail($agentId)->affectations()->with(self::RELATIONS)->orderByDesc('date_debut')->get();

        return $this->buildResponse(true, "Affectations de l'agent récupérées.", $liste->map(fn ($a) => $this->item($a))->all());
    }

    public function activeForAgent(string $agentId): JsonResponse
    {
        $liste = Agent::findOrFail($agentId)->affectations()->etat('active')->with(self::RELATIONS)->orderByDesc('date_debut')->get();

        return $this->buildResponse(true, "Affectations en cours de l'agent.", $liste->map(fn ($a) => $this->item($a))->all());
    }

    public function store(Request $request, string $agentId): JsonResponse
    {
        $data = $request->validate(self::zoneRules() + ['date_debut' => 'nullable|date']);
        $aff = $this->service->create(Agent::findOrFail($agentId), $data, $request->user());

        return $this->buildResponse(true, 'Affectation créée avec succès.', $this->item($aff->load(self::RELATIONS)));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['date_fin' => 'sometimes|nullable|date', 'motif' => 'sometimes|nullable|string|max:255']);

        return $this->done('Affectation modifiée.', $this->service->update(Affectation::findOrFail($id), $data, $request->user()));
    }

    public function transfer(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(self::zoneRules() + ['date_effet' => 'nullable|date']);

        return $this->done('Agent transféré. Son ancienne affectation est conservée dans l\'historique.', $this->service->transfer(Affectation::findOrFail($id), $data, $request->user()));
    }

    public function suspend(Request $request, string $id): JsonResponse
    {
        return $this->done('Affectation suspendue.', $this->service->suspend(Affectation::findOrFail($id), $this->motif($request), $request->user()));
    }

    public function resume(Request $request, string $id): JsonResponse
    {
        return $this->done('Affectation reprise.', $this->service->resume(Affectation::findOrFail($id), $this->motif($request), $request->user()));
    }

    public function complete(Request $request, string $id): JsonResponse
    {
        return $this->done('Affectation clôturée.', $this->service->complete(Affectation::findOrFail($id), $this->motif($request), $request->user()));
    }

    /** Route DELETE historique : révoque l'affectation, sans plus jamais l'effacer. */
    public function destroy(Request $request, string $id): JsonResponse
    {
        return $this->done('Affectation révoquée. Elle reste dans l\'historique.', $this->service->revoke(Affectation::findOrFail($id), $this->motif($request), $request->user()));
    }

    public function history(string $id): JsonResponse
    {
        $lignes = Affectation::findOrFail($id)->historiques()->get()->map(fn ($h) => [
            'id' => $h->id, 'action' => $h->action, 'libelle' => $h->libelle(), 'avant' => $h->avant, 'apres' => $h->apres,
            'motif' => $h->motif, 'auteur' => $h->user_nom, 'date' => $h->created_at?->toIso8601String(),
        ]);

        return $this->buildResponse(true, "Historique de l'affectation.", $lignes->all());
    }

    public static function zoneRules(): array
    {
        return [
            'quartier_id' => 'required|string|exists:quartiers,id', 'carre_id' => 'nullable|string|exists:carres,id',
            'campagne_id' => 'nullable|string|exists:campagnes,id', 'date_fin' => 'nullable|date', 'motif' => 'nullable|string|max:255',
        ];
    }

    public static function filterRules(): array
    {
        return [
            'q' => 'nullable|string|max:100', 'agent_id' => 'nullable|string|max:36', 'quartier_id' => 'nullable|string|max:36',
            'campagne_id' => 'nullable|string|max:36', 'assigned_by' => 'nullable|string|max:36',
            'etat' => ['nullable', Rule::in(array_keys(Affectation::ETATS))], 'du' => 'nullable|date', 'au' => 'nullable|date',
        ];
    }

    /** Filtres communs à l'API et au back-office. */
    public static function filter($query, Request $request)
    {
        return $query
            ->when($request->input('q'), fn ($q, $v) => $q->whereHas('agent', fn ($a) => $a->where('matricule', 'like', "%{$v}%")
                ->orWhereHas('personne', fn ($p) => $p->where('nom', 'like', "%{$v}%")->orWhere('prenom', 'like', "%{$v}%"))))
            ->when($request->input('agent_id'), fn ($q, $v) => $q->where('agent_id', $v))
            ->when($request->input('campagne_id'), fn ($q, $v) => $q->where('campagne_id', $v))
            ->when($request->input('assigned_by'), fn ($q, $v) => $q->where('assigned_by', $v))
            ->when($request->input('quartier_id'), fn ($q, $v) => $q->where(fn ($w) => $w->where('quartier_id', $v)->orWhereHas('carre', fn ($c) => $c->where('quartier_id', $v))))
            ->when($request->input('etat'), fn ($q, $v) => $q->etat($v))
            // Période : affectations qui la chevauchent.
            ->when($request->input('du'), fn ($q, $v) => $q->where(fn ($w) => $w->whereNull('date_fin')->orWhereDate('date_fin', '>=', $v)))
            ->when($request->input('au'), fn ($q, $v) => $q->whereDate('date_debut', '<=', $v));
    }

    private function motif(Request $request): ?string
    {
        return $request->validate(['motif' => 'nullable|string|max:255'])['motif'] ?? null;
    }

    private function done(string $message, Affectation $aff): JsonResponse
    {
        return $this->buildResponse(true, $message, $this->item($aff->load(self::RELATIONS)));
    }

    private function item(Affectation $a): array
    {
        $quartier = $a->quartier ?? $a->carre?->quartier;
        $ref = fn ($m) => $m ? ['id' => $m->id, 'nom' => $m->nom] : null;

        return [
            'id' => $a->id,
            'agent_id' => $a->agent_id,
            'agent' => $a->agent ? ['id' => $a->agent->id, 'matricule' => $a->agent->matricule, 'nom' => trim("{$a->agent->personne?->prenom} {$a->agent->personne?->nom}")] : null,
            'fonction' => $ref($a->fonction),
            'quartier_id' => $quartier?->id,
            'quartier' => $ref($quartier),
            'carre_id' => $a->carre_id,
            'carre' => $ref($a->carre),
            'campagne_id' => $a->campagne_id,
            'campagne' => $ref($a->campagne),
            'date_debut' => $a->date_debut?->toIso8601String(),
            'date_fin' => $a->date_fin?->toIso8601String(),
            'statut' => $a->statut,
            'etat' => $a->etat(),
            'etat_libelle' => $a->etatLibelle(),
            'motif' => $a->motif,
            'responsable' => $a->responsable,
            'assigned_by' => $a->assigned_by,
            'affectation_precedente_id' => $a->affectation_precedente_id,
            'created_at' => $a->created_at?->toIso8601String(),
            'updated_at' => $a->updated_at?->toIso8601String(),
        ];
    }
}
