<?php

namespace App\Http\Controllers;

use App\Enums\AgentStatut;
use App\Enums\CampagneStatut;
use App\Http\Controllers\Api\v1\AssignmentApiController;
use App\Models\Affectation;
use App\Models\Agent;
use App\Models\Campagne;
use App\Models\Parameters\Quartier;
use App\Services\AgentScopeService;
use App\Services\AssignmentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Back-office des affectations (AFF-001). Les règles métier sont dans AssignmentService. */
class AffectationController extends Controller
{
    public function __construct(private readonly AssignmentService $service, private readonly AgentScopeService $scope) {}

    public function index(Request $request)
    {
        Gate::authorize('can', 'USER_MANAGE');
        $request->validate(AssignmentApiController::filterRules());
        $affectations = AssignmentApiController::filter($this->service->visibleQuery($request->user()), $request)
            ->with(['agent' => fn ($q) => $q->withTrashed()->with('personne'), 'quartier', 'carre.quartier', 'campagne'])
            ->orderByDesc('date_debut')->orderBy('id')->paginate(15)->withQueryString();

        return view('affectation.index', ['affectations' => $affectations, 'quartiers' => $this->quartiers(), 'campagnes' => Campagne::orderBy('nom')->get()]);
    }

    public function supervision(Request $request)
    {
        Gate::authorize('can', 'USER_MANAGE');

        return view('affectation.supervision', ['lignes' => $this->service->supervision($request->user())]);
    }

    public function create(Request $request)
    {
        Gate::authorize('can', 'USER_MANAGE');
        $agents = Agent::with(['personne', 'fonction'])->where('statut', AgentStatut::ACTIF)->get()->sortBy(fn ($a) => $a->personne?->nom)->values();

        return view('affectation.create', ['agents' => $agents, 'agentId' => $request->query('agent_id')] + $this->zones());
    }

    public function store(Request $request)
    {
        Gate::authorize('can', 'USER_MANAGE');
        $data = $request->validate(AssignmentApiController::zoneRules() + ['agent_id' => 'required|string|exists:agents,id', 'date_debut' => 'nullable|date']);
        $aff = $this->service->create(Agent::findOrFail($data['agent_id']), $data, $request->user());

        return redirect()->route('affectation.show', $aff)->with('success', "L'affectation a été enregistrée.");
    }

    public function show(Request $request, string $affectation)
    {
        Gate::authorize('can', 'USER_MANAGE');

        return view('affectation.show', ['aff' => $this->visible($request, $affectation)]);
    }

    public function transferForm(Request $request, string $affectation)
    {
        Gate::authorize('can', 'USER_MANAGE');
        $aff = $this->visible($request, $affectation);
        abort_unless($aff->estOuverte(), 404);

        return view('affectation.transfer', ['aff' => $aff] + $this->zones());
    }

    public function transfer(Request $request, string $affectation)
    {
        Gate::authorize('can', 'USER_MANAGE');
        $data = $request->validate(AssignmentApiController::zoneRules() + ['date_effet' => 'nullable|date']);
        $nouvelle = $this->service->transfer($this->visible($request, $affectation), $data, $request->user());

        return redirect()->route('affectation.show', $nouvelle)->with('success', "L'agent a été transféré. Son ancienne affectation reste dans l'historique.");
    }

    public function action(Request $request, string $affectation, string $action)
    {
        Gate::authorize('can', 'USER_MANAGE');
        $motif = $request->validate(['motif' => 'nullable|string|max:255'])['motif'] ?? null;
        $aff = $this->visible($request, $affectation);
        $message = match ($action) {
            'suspend' => ["L'affectation est suspendue.", $this->service->suspend($aff, $motif, $request->user())],
            'resume' => ["L'affectation a repris.", $this->service->resume($aff, $motif, $request->user())],
            'complete' => ["L'affectation est clôturée.", $this->service->complete($aff, $motif, $request->user())],
        };

        return redirect()->route('affectation.show', $aff)->with('success', $message[0]);
    }

    private function visible(Request $request, string $id): Affectation
    {
        return $this->service->visibleQuery($request->user())
            ->with(['agent' => fn ($q) => $q->withTrashed()->with('personne'), 'fonction', 'quartier', 'carre.quartier', 'campagne', 'auteur', 'precedente.quartier', 'precedente.carre.quartier', 'historiques'])
            ->findOrFail($id);
    }

    private function quartiers()
    {
        $permis = $this->scope->getAuthorizedQuartierIds();

        return Quartier::with(['carres' => fn ($q) => $q->where('is_active', true)])->where('is_active', true)
            ->when($permis !== null, fn ($q) => $q->whereIn('id', $permis))->orderBy('nom')->get();
    }

    private function zones(): array
    {
        return ['quartiers' => $this->quartiers(), 'campagnes' => Campagne::where('statut', CampagneStatut::OUVERTE)->orderBy('nom')->get()];
    }
}
