<?php

namespace App\Services;

use App\Enums\AgentStatut;
use App\Enums\CampagneStatut;
use App\Exceptions\AssignmentException;
use App\Models\Affectation;
use App\Models\Agent;
use App\Models\Campagne;
use App\Models\Parameters\Carre;
use App\Models\Parameters\Quartier;
use App\Models\Recensement;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Gestion centralisée des affectations (AFF-001). Seul point d'écriture pour le travail d'enquête.
 *
 * - Un agent travaille dans UN SEUL quartier à la fois (plusieurs carrés possibles dans ce quartier) ;
 *   plusieurs agents peuvent partager un quartier. Les fonctions d'encadrement (délégué, chef de
 *   carré) posées depuis les écrans Quartier/Carré ne comptent pas.
 * - Une affectation n'est jamais effacée ni réécrite : un changement de zone clôture l'ancienne et
 *   en crée une nouvelle. Chaque opération écrit une ligne d'historique dans la même transaction.
 * - Concurrence : la ligne de l'agent est verrouillée (SELECT … FOR UPDATE) avant tout contrôle.
 */
class AssignmentService
{
    public function __construct(private readonly AgentScopeService $scope) {}

    /** @param array{quartier_id:string, carre_id?:?string, campagne_id?:?string, date_debut?:mixed, date_fin?:mixed, motif?:?string} $data */
    public function create(Agent $agent, array $data, ?User $auteur): Affectation
    {
        return DB::transaction(function () use ($agent, $data, $auteur) {
            $agent = $this->lockAgent($agent->id);
            $this->authorize($auteur, $agent, [$data['quartier_id'] ?? null]);
            $this->assertAgentActif($agent);
            [$quartier, $carre] = $this->zone($data['quartier_id'] ?? null, $data['carre_id'] ?? null);
            [$debut, $fin] = $this->periode($data['date_debut'] ?? null, $data['date_fin'] ?? null);
            $this->assertSansConflit($agent, $quartier, $carre, $debut, $fin);

            $aff = $this->insert($agent, $quartier, $carre, $this->campagneId($data), $debut, $fin, $data['motif'] ?? null, $auteur);
            $this->log($aff, 'creation', null, $auteur, $data['motif'] ?? null);

            return $aff;
        });
    }

    /** Seules la date de fin et la note se corrigent ; la zone et l'agent ne changent que par transfert. */
    public function update(Affectation $affectation, array $data, ?User $auteur): Affectation
    {
        return $this->change($affectation, $auteur, function (Affectation $aff) use ($data) {
            $this->assertOuverte($aff);
            if (array_key_exists('date_fin', $data)) {
                $fin = $this->fin($data['date_fin']);
                if ($fin && ($fin->isPast() || $fin->lt($aff->date_debut))) {
                    throw new AssignmentException('La date de fin doit être future et postérieure au début.', 422, 'date_fin');
                }
                $aff->date_fin = $fin;
                [$quartier, $carre] = [$aff->quartier ?? $aff->carre?->quartier, $aff->carre];
                if ($quartier) {
                    $this->assertSansConflit($aff->agent, $quartier, $carre, $aff->date_debut, $fin, [$aff->id]);
                }
            }
            if (array_key_exists('motif', $data)) {
                $aff->motif = $data['motif'];
            }

            return 'modification';
        }, $data['motif'] ?? null);
    }

    /**
     * Transfert : clôture l'affectation à la date d'effet et crée la nouvelle. Vers un autre quartier,
     * toutes les affectations d'enquête ouvertes de l'agent sont clôturées (un seul quartier à la fois).
     */
    public function transfer(Affectation $affectation, array $data, ?User $auteur): Affectation
    {
        return DB::transaction(function () use ($affectation, $data, $auteur) {
            $agent = $this->lockAgent($affectation->agent_id);
            $aff = Affectation::query()->lockForUpdate()->findOrFail($affectation->id);
            $ancienQuartier = $aff->quartier_id ?: $aff->carre?->quartier_id;
            $this->authorize($auteur, $agent, [$ancienQuartier, $data['quartier_id'] ?? null]);
            $this->assertAgentActif($agent);
            $this->assertOuverte($aff);
            [$quartier, $carre] = $this->zone($data['quartier_id'] ?? null, $data['carre_id'] ?? null);

            if ((string) $ancienQuartier === (string) $quartier->id && (string) $aff->carre_id === (string) $carre?->id) {
                throw new AssignmentException("L'agent est déjà affecté à cette zone.", 422, 'quartier_id');
            }
            [$effet, $fin] = $this->periode($data['date_effet'] ?? null, $data['date_fin'] ?? null);
            $motif = $data['motif'] ?? null;

            $aClore = (string) $ancienQuartier === (string) $quartier->id
                ? collect([$aff])
                : $this->ouvertes($agent)->lockForUpdate()->get()->push($aff)->unique('id');
            foreach ($aClore as $ancienne) {
                $avant = $this->snapshot($ancienne);
                if ($ancienne->date_debut && $ancienne->date_debut->gte($effet) && $effet->isFuture()) {
                    // Affectation à venir qui n'aura jamais commencé.
                    $ancienne->statut = Affectation::STATUT_REVOQUE;
                } elseif ($effet->isFuture()) {
                    $limite = $effet->copy()->subSecond();
                    $ancienne->date_fin = $ancienne->date_fin && $ancienne->date_fin->lt($limite) ? $ancienne->date_fin : $limite;
                } else {
                    $ancienne->statut = $ancienne->etat() === 'future' ? Affectation::STATUT_REVOQUE : Affectation::STATUT_TERMINE;
                    $ancienne->date_fin = $ancienne->statut === Affectation::STATUT_TERMINE ? $effet : $ancienne->date_fin;
                }
                $ancienne->save();
                $this->log($ancienne, 'transfert_sortant', $avant, $auteur, $motif);
            }

            $this->assertSansConflit($agent, $quartier, $carre, $effet, $fin);
            $nouvelle = $this->insert($agent, $quartier, $carre, $this->campagneId($data) ?? $aff->campagne_id, $effet, $fin, $motif, $auteur, $aff->id);
            $this->log($nouvelle, 'transfert_entrant', null, $auteur, $motif);

            return $nouvelle;
        });
    }

    public function suspend(Affectation $affectation, ?string $motif, ?User $auteur): Affectation
    {
        return $this->change($affectation, $auteur, function (Affectation $aff) {
            if (! in_array($aff->etat(), ['active', 'future'], true)) {
                throw new AssignmentException('Seule une affectation active ou à venir peut être suspendue.', 409);
            }
            $aff->statut = Affectation::STATUT_SUSPENDU;

            return 'suspension';
        }, $motif);
    }

    public function resume(Affectation $affectation, ?string $motif, ?User $auteur): Affectation
    {
        return $this->change($affectation, $auteur, function (Affectation $aff) {
            if ($aff->etat() !== 'suspendue') {
                throw new AssignmentException('Seule une affectation suspendue peut reprendre. Une affectation clôturée ne se réactive pas : créez-en une nouvelle.', 409);
            }
            $this->assertAgentActif($aff->agent);
            $aff->statut = Affectation::STATUT_ACTIF;

            return 'reprise';
        }, $motif);
    }

    public function complete(Affectation $affectation, ?string $motif, ?User $auteur, bool $controler = true): Affectation
    {
        return $this->change($affectation, $auteur, function (Affectation $aff) {
            $this->assertOuverte($aff);
            $future = $aff->date_debut && $aff->date_debut->isFuture();
            $aff->statut = $future ? Affectation::STATUT_REVOQUE : Affectation::STATUT_TERMINE;
            $aff->date_fin = $future ? $aff->date_fin : now();

            return $future ? 'revocation' : 'cloture';
        }, $motif, $controler);
    }

    /** Annulation (ancienne « suppression ») : l'affectation reste en base, révoquée. */
    public function revoke(Affectation $affectation, ?string $motif, ?User $auteur): Affectation
    {
        return $this->change($affectation, $auteur, function (Affectation $aff) {
            $this->assertOuverte($aff);
            $aff->statut = Affectation::STATUT_REVOQUE;
            $aff->date_fin = $aff->date_debut && $aff->date_debut->isFuture() ? $aff->date_fin : now();

            return 'revocation';
        }, $motif);
    }

    /** Départ d'un agent (droit déjà contrôlé par l'appelant) : toutes ses affectations ouvertes sont clôturées. */
    public function closeAllFor(Agent $agent, string $motif, ?User $auteur): void
    {
        Affectation::where('agent_id', $agent->id)->whereIn('statut', Affectation::STATUTS_OUVERTS)->get()
            ->filter->estOuverte()
            ->each(fn (Affectation $aff) => $this->complete($aff, $motif, $auteur, false));
    }

    /** Affectations d'un agent pour son application mobile : en cours, suspendues, à venir et récentes. */
    public function forMobile(?User $user): array
    {
        $agent = $this->scope->getCurrentAgent($user);
        $libre = $this->scope->isAdmin($user);
        $liste = $agent
            ? Affectation::with(['quartier', 'carre.quartier', 'campagne', 'auteur'])->where('agent_id', $agent->id)
                ->orderByDesc('date_debut')->limit(50)->get()
            : collect();
        $items = $liste->map(fn ($a) => $this->mobileItem($a, $agent))->values();
        $actives = $items->where('etat', 'active')->values();

        return [
            'assignments' => $items->all(),
            'active' => $actives->first(),
            // Change dès qu'une affectation est créée, modifiée, ou change d'état par sa date.
            'version' => sha1(json_encode([$libre, $items->map(fn ($i) => [$i['id'], $i['etat'], $i['dateDebut'], $i['dateFin'], $i['quartier'], $i['carre']['id'] ?? null])->all()])),
            'unrestricted' => $libre,
            'canCollect' => $libre || $actives->isNotEmpty(),
            'serverTime' => now()->toIso8601String(),
        ];
    }

    public function mobileItem(Affectation $aff, Agent $agent): array
    {
        $quartier = $aff->quartier ?? $aff->carre?->quartier;
        $chef = $aff->carre?->chef_carre?->personne;
        $etat = $aff->etat();
        $fiches = Recensement::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('enqueteur_id', $agent->id)
            ->when($aff->carre_id, fn ($q) => $q->where('carre_id', $aff->carre_id), fn ($q) => $q->where('quartier_id', $aff->quartier_id))->count();
        $campagne = $aff->campagne;

        return [
            'id' => $aff->id,
            'campaign' => $campagne ? [
                'id' => $campagne->id,
                'nom' => $campagne->nom,
                'statut' => $campagne->statut?->value,
                'dateDebut' => $campagne->date_ouverture?->toDateString(),
                'dateFin' => $campagne->date_cloture?->toDateString(),
                'annee' => $campagne->date_ouverture?->year,
            ] : null,
            'quartier' => $quartier ? ['id' => $quartier->id, 'nom' => $quartier->nom] : null,
            'carre' => $aff->carre ? ['id' => $aff->carre->id, 'nom' => $aff->carre->nom] : null,
            'secteurs' => [],
            // Vrai responsable (auteur de l'affectation) ; vide si inconnu, jamais l'agent lui-même.
            'responsable' => $aff->responsable ?? ($aff->auteur ? trim("{$aff->auteur->firstname} {$aff->auteur->lastname}") : ''),
            'telephoneResponsable' => $aff->auteur?->telephone ?? '',
            'chefDeCarre' => $chef ? trim("{$chef->prenom} {$chef->nom}") : null,
            'telephoneChefDeCarre' => $chef?->telephone,
            'dateDebut' => $aff->date_debut?->toDateString(),
            'dateFin' => $aff->date_fin?->toDateString(),
            'statut' => ['active' => 'Active', 'future' => 'Future', 'suspendue' => 'Suspendue'][$etat] ?? 'Terminée',
            'etat' => $etat,
            'motif' => $aff->motif,
            // Aucun objectif chiffré n'existe dans le modèle : 0 = « pas d'objectif » (masqué par le mobile).
            'fichesAttribuees' => 0,
            'fichesRealisees' => $fiches,
        ];
    }

    /** Agents et affectations par quartier, comptés en base. */
    public function supervision(?User $user): Collection
    {
        $permis = $this->scope->getAuthorizedQuartierIds($user);
        $affs = Affectation::with(['agent.personne', 'carre', 'fonction'])->whereIn('statut', Affectation::STATUTS_OUVERTS)->whereHas('agent')->get()->filter->estOuverte();
        $parQuartier = $affs->groupBy(fn ($a) => (string) ($a->quartier_id ?: $a->carre?->quartier_id));

        return Quartier::query()->when($permis !== null, fn ($q) => $q->whereIn('id', $permis))->orderBy('nom')->get()
            ->map(function ($q) use ($parQuartier) {
                $lignes = $parQuartier->get((string) $q->id, collect())->sortBy(fn ($a) => $a->etat())->values();
                $compte = fn (string $etat) => $lignes->filter(fn ($a) => $a->etat() === $etat)->count();

                return (object) ['quartier' => $q, 'affectations' => $lignes, 'agents' => $lignes->unique('agent_id')->count(),
                    'actives' => $compte('active'), 'suspendues' => $compte('suspendue'), 'futures' => $compte('future')];
            });
    }

    /** Liste cloisonnée au périmètre du responsable (administrateur : tout). */
    public function visibleQuery(?User $user): Builder
    {
        $permis = $this->scope->getAuthorizedQuartierIds($user);

        return Affectation::query()->when($permis !== null, fn ($q) => $q->where(fn ($w) => $w
            ->whereIn('quartier_id', $permis)->orWhereHas('carre', fn ($c) => $c->whereIn('quartier_id', $permis))));
    }

    // ------------------------------------------------------------------

    private function change(Affectation $affectation, ?User $auteur, callable $apply, ?string $motif, bool $controler = true): Affectation
    {
        return DB::transaction(function () use ($affectation, $auteur, $apply, $motif, $controler) {
            $agent = $this->lockAgent($affectation->agent_id);
            $aff = Affectation::query()->lockForUpdate()->findOrFail($affectation->id);
            $aff->setRelation('agent', $agent);
            if ($controler) {
                $this->authorize($auteur, $agent, [$aff->quartier_id ?: $aff->carre?->quartier_id]);
            }
            $avant = $this->snapshot($aff);
            $action = $apply($aff);
            $aff->save();
            $this->log($aff, $action, $avant, $auteur, $motif);

            return $aff;
        });
    }

    private function lockAgent(string $id): Agent
    {
        return Agent::query()->withTrashed()->lockForUpdate()->findOrFail($id);
    }

    /** Responsable non administrateur : uniquement son périmètre, et jamais sa propre affectation. Null = processus interne. */
    private function authorize(?User $auteur, Agent $agent, array $quartierIds): void
    {
        if (! $auteur || $this->scope->isAdmin($auteur)) {
            return;
        }
        if ((string) $agent->user_id === (string) $auteur->id) {
            throw new AssignmentException('Vous ne pouvez pas gérer votre propre affectation.', 403, 'agent_id', 'forbidden');
        }
        foreach ($quartierIds as $id) {
            if (! $this->scope->canAccessQuartier($id, $auteur)) {
                throw new AssignmentException("Ce quartier n'est pas dans votre périmètre d'administration.", 403, 'quartier_id', 'forbidden');
            }
        }
    }

    private function assertAgentActif(Agent $agent): void
    {
        if ($agent->trashed() || $agent->statut !== AgentStatut::ACTIF) {
            throw new AssignmentException("Cet agent n'est pas actif : il ne peut pas recevoir d'affectation.", 422, 'agent_id');
        }
        if (! $agent->fonction_id) {
            throw new AssignmentException("La fonction de l'agent doit être renseignée avant de l'affecter.", 422, 'agent_id');
        }
    }

    private function assertOuverte(Affectation $aff): void
    {
        if (! $aff->estOuverte()) {
            throw new AssignmentException('Cette affectation est déjà close : son historique ne peut plus être modifié.', 409);
        }
    }

    /** @return array{0: Quartier, 1: ?Carre} */
    private function zone(mixed $quartierId, mixed $carreId): array
    {
        $quartier = $quartierId ? Quartier::query()->where('is_active', true)->find($quartierId) : null;
        if (! $quartier) {
            throw new AssignmentException('Quartier inconnu ou désactivé.', 422, 'quartier_id');
        }
        if (! $carreId) {
            return [$quartier, null];
        }
        $carre = Carre::query()->where('is_active', true)->find($carreId);
        if (! $carre || (string) $carre->quartier_id !== (string) $quartier->id) {
            throw new AssignmentException("Ce carré est inconnu, désactivé ou n'appartient pas au quartier choisi.", 422, 'carre_id');
        }

        return [$quartier, $carre];
    }

    /** @return array{0: CarbonInterface, 1: ?CarbonInterface} */
    private function periode(mixed $debut, mixed $fin): array
    {
        $debut = $debut ? Carbon::parse($debut)->startOfDay() : now();
        if ($debut->isToday()) {
            $debut = now();
        } elseif ($debut->isPast()) {
            throw new AssignmentException('La date de début ne peut pas être passée.', 422, 'date_debut');
        }
        $fin = $this->fin($fin);
        if ($fin && $fin->lt($debut)) {
            throw new AssignmentException('La date de fin doit être postérieure à la date de début.', 422, 'date_fin');
        }

        return [$debut, $fin];
    }

    private function fin(mixed $fin): ?CarbonInterface
    {
        return $fin ? Carbon::parse($fin)->endOfDay()->startOfSecond() : null;
    }

    private function campagneId(array $data): ?string
    {
        if (! empty($data['campagne_id'])) {
            $campagne = Campagne::find($data['campagne_id']);
            if (! $campagne || $campagne->statut !== CampagneStatut::OUVERTE) {
                throw new AssignmentException("Cette campagne n'est pas ouverte.", 422, 'campagne_id');
            }

            return $campagne->id;
        }
        // BE-001 : rattachement automatique seulement s'il existe UNE campagne ouverte.
        $ouvertes = Campagne::where('statut', CampagneStatut::OUVERTE)->limit(2)->pluck('id');

        return $ouvertes->count() === 1 ? $ouvertes->first() : null;
    }

    /** Affectations d'enquête non closes de l'agent (hors encadrement). */
    private function ouvertes(Agent $agent): Builder
    {
        return Affectation::query()->where('agent_id', $agent->id)->whereIn('statut', Affectation::STATUTS_OUVERTS)
            ->where(fn ($q) => $q->whereNull('date_fin')->orWhere('date_fin', '>=', now()))
            ->where(fn ($q) => $q->where('fonction_id', $agent->fonction_id)
                ->orWhereHas('fonction', fn ($f) => $f->whereNotIn('code', Affectation::FONCTIONS_ENCADREMENT)));
    }

    private function assertSansConflit(Agent $agent, Quartier $quartier, ?Carre $carre, CarbonInterface $debut, ?CarbonInterface $fin, array $sauf = []): void
    {
        $memePeriode = $this->ouvertes($agent)->with(['quartier', 'carre.quartier'])->whereNotIn('id', $sauf)
            ->where(fn ($q) => $q->whereNull('date_fin')->orWhere('date_fin', '>=', $debut))
            ->when($fin, fn ($q) => $q->where('date_debut', '<=', $fin))->get();

        foreach ($memePeriode as $autre) {
            $autreQuartier = $autre->quartier ?? $autre->carre?->quartier;
            if ((string) $autreQuartier?->id !== (string) $quartier->id) {
                throw new AssignmentException("Cet agent a déjà une affectation ({$autre->etatLibelle()}) dans le quartier {$autreQuartier?->nom} sur cette période : utilisez le transfert.", 409, 'quartier_id', 'conflict');
            }
            if (! $carre || ! $autre->carre_id || (string) $autre->carre_id === (string) $carre->id) {
                throw new AssignmentException('Cet agent est déjà affecté à cette zone sur cette période.', 409, 'quartier_id', 'conflict');
            }
        }
    }

    private function insert(Agent $agent, Quartier $quartier, ?Carre $carre, ?string $campagneId, CarbonInterface $debut, ?CarbonInterface $fin, ?string $motif, ?User $auteur, ?string $precedenteId = null): Affectation
    {
        return Affectation::create([
            'agent_id' => $agent->id, 'fonction_id' => $agent->fonction_id, 'quartier_id' => $quartier->id, 'carre_id' => $carre?->id,
            'campagne_id' => $campagneId, 'date_debut' => $debut, 'date_fin' => $fin, 'motif' => $motif, 'statut' => Affectation::STATUT_ACTIF,
            'responsable' => $auteur ? (trim("{$auteur->firstname} {$auteur->lastname}") ?: null) : null,
            'assigned_by' => $auteur?->id, 'affectation_precedente_id' => $precedenteId,
        ]);
    }

    private function snapshot(Affectation $aff): array
    {
        return ['quartier_id' => $aff->quartier_id, 'carre_id' => $aff->carre_id, 'campagne_id' => $aff->campagne_id, 'statut' => $aff->statut,
            'date_debut' => $aff->date_debut?->toDateTimeString(), 'date_fin' => $aff->date_fin?->toDateTimeString(), 'motif' => $aff->motif];
    }

    private function log(Affectation $aff, string $action, ?array $avant, ?User $auteur, ?string $motif): void
    {
        $aff->historiques()->create([
            'action' => $action, 'ancien_statut' => $avant['statut'] ?? null, 'nouveau_statut' => $aff->statut,
            'avant' => $avant, 'apres' => $this->snapshot($aff), 'motif' => $motif, 'user_id' => $auteur?->id,
            'user_nom' => $auteur ? (trim("{$auteur->firstname} {$auteur->lastname}") ?: $auteur->email) : null,
        ]);
    }
}
