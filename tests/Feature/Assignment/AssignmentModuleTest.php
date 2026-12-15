<?php

namespace Tests\Feature\Assignment;

use App\Models\Affectation;
use App\Models\AffectationHistorique;
use App\Models\Agent;
use App\Models\Maison;
use App\Models\Operateur;
use App\Models\Parameters\Fonction;
use App\Models\Permission;
use App\Models\Recensement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Security\Concerns\CreatesFieldAgents;
use Tests\TestCase;

/** AFF-001 : parcours complet des affectations (API d'administration, mobile, back-office). */
class AssignmentModuleTest extends TestCase
{
    use CreatesFieldAgents, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->makeUser('ROLE_ADMIN');
    }

    private function as(User $user): static
    {
        $this->resetAuth();

        return $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($user));
    }

    private function donnerAccesAdministration(User $user): void
    {
        foreach (['USER_MANAGE', 'PARAM_VIEW'] as $name) {
            $perm = Permission::firstOrCreate(['name' => $name], ['id' => (string) Str::uuid()]);
            $user->roles()->first()->permissions()->syncWithoutDetaching([$perm->id]);
        }
    }

    private function affecter(Agent $agent, array $data)
    {
        return $this->as($this->admin)->postJson("/api/v1/admin/agents/{$agent->id}/affectations", $data);
    }

    private function menage(User $user, $quartier, $carre, ?string $uuid = null): array
    {
        $uuid ??= (string) Str::uuid();
        $reponse = $this->as($user)->postJson('/api/v1/sync', ['recensements' => [[
            'uuid' => $uuid, 'quartier_id' => $quartier->id, 'carre_id' => $carre->id, 'adresse' => 'TEST_Rue',
            'chef_nom' => 'TEST_N', 'chef_prenom' => 'TEST_P', 'nombre_personnes' => 1,
        ]]]);

        return [$uuid, $reponse];
    }

    public function test_creation_agent_avec_quartier_puis_recuperation_mobile(): void
    {
        $q = $this->quartier('Q1');
        $f = Fonction::create(['id' => (string) Str::uuid(), 'nom' => 'Enquêteur', 'code' => 'ENQUETEUR', 'slug' => 'enqueteur']);
        $this->as($this->admin)->postJson('/api/v1/admin/agents', [
            'prenom' => 'TEST_A', 'nom' => 'TEST_B', 'email' => 'test_aff@test.local', 'telephone' => '66000000',
            'fonction_id' => $f->id, 'sexe' => 'M', 'matricule' => 'TEST_AFF1', 'quartier_id' => $q->id,
        ])->assertOk();

        $agent = Agent::where('matricule', 'TEST_AFF1')->firstOrFail();
        $aff = $agent->affectations()->sole();
        $this->assertSame($q->id, $aff->quartier_id);
        $this->assertSame($this->admin->id, $aff->assigned_by);
        $this->assertSame('creation', $aff->historiques()->sole()->action);

        $agent->user->forceFill(['must_change_password' => false])->save();
        $this->as($agent->user->fresh())->getJson('/api/v1/me/assignments')->assertOk()
            ->assertJsonPath('data.active.quartier.id', $q->id)
            ->assertJsonPath('data.active.statut', 'Active')
            ->assertJsonPath('data.active.campaign', null)
            ->assertJsonPath('data.active.dateFin', null)
            ->assertJsonPath('data.active.responsable', 'TEST_ROLE_ADMIN TEST_User')
            ->assertJsonPath('data.canCollect', true)
            ->assertJsonPath('data.unrestricted', false);
    }

    public function test_creation_agent_sans_quartier_reste_possible_mais_sans_collecte(): void
    {
        [$user] = $this->fieldAgent('ROLE_ENQUETEUR');
        $this->as($user)->getJson('/api/v1/me/assignments')->assertOk()
            ->assertJsonPath('data.canCollect', false)->assertJsonPath('data.active', null);
        $q = $this->quartier('Q1');
        [, $r] = $this->menage($user, $q, $this->carre($q, 'C1'));
        $r->assertJsonPath('data.results.0.reason', 'out_of_scope');
    }

    public function test_collecte_autorisee_dans_la_zone_refusee_dehors_et_affectation_memorisee(): void
    {
        [$user, $agent] = $this->fieldAgent('ROLE_ENQUETEUR');
        $q1 = $this->quartier('Q1');
        $c1 = $this->carre($q1, 'C1');
        $q2 = $this->quartier('Q2');
        $c2 = $this->carre($q2, 'C2');
        $affId = $this->affecter($agent, ['quartier_id' => $q1->id])->assertOk()->json('data.id');

        [$uuid] = $this->menage($user, $q1, $c1);
        $this->assertSame($affId, Recensement::withoutGlobalScopes()->findOrFail($uuid)->affectation_id);
        [$hors, $r] = $this->menage($user, $q2, $c2);
        $r->assertJsonPath('data.results.0.reason', 'out_of_scope');
        $this->assertNull(Recensement::withoutGlobalScopes()->find($hors));

        // Transfert : la fiche passée garde son affectation d'origine, la nouvelle zone remplace l'ancienne.
        $nouvelle = $this->as($this->admin)->postJson("/api/v1/admin/affectations/{$affId}/transfer", ['quartier_id' => $q2->id, 'motif' => 'TEST_renfort'])
            ->assertOk()->assertJsonPath('data.affectation_precedente_id', $affId)->json('data.id');
        $this->assertSame($affId, Recensement::withoutGlobalScopes()->findOrFail($uuid)->affectation_id);
        [$u2] = $this->menage($user, $q2, $c2);
        $this->assertSame($nouvelle, Recensement::withoutGlobalScopes()->findOrFail($u2)->affectation_id);
        [, $r] = $this->menage($user, $q1, $c1);
        $r->assertJsonPath('data.results.0.reason', 'out_of_scope');

        $ancienne = Affectation::findOrFail($affId);
        $this->assertSame('termine', $ancienne->statut);
        $this->assertSame($q1->id, $ancienne->quartier_id);
        $this->as($this->admin)->getJson("/api/v1/admin/affectations/{$affId}/history")->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonFragment(['action' => 'transfert_sortant', 'motif' => 'TEST_renfort']);
    }

    public function test_habitat_et_operateur_memorisent_aussi_l_affectation(): void
    {
        [$user, $agent] = $this->fieldAgent('ROLE_ENQUETEUR');
        $q = $this->quartier('Q1');
        $c = $this->carre($q, 'C1');
        $affId = $this->affecter($agent, ['quartier_id' => $q->id])->json('data.id');
        [$h, $o] = [(string) Str::uuid(), (string) Str::uuid()];
        // Un affectation_id fourni par l'appareil est ignoré : seul le serveur le détermine.
        $this->as($user)->postJson('/api/v1/sync', [
            'maisons' => [['uuid' => $h, 'quartier_id' => $q->id, 'carre_id' => $c->id, 'numero_porte' => 'TEST-1', 'adresse' => 'TEST_Rue', 'affectation_id' => (string) Str::uuid()]],
            'operateurs' => [['uuid' => $o, 'quartier_id' => $q->id, 'carre_id' => $c->id, 'nom_commercial' => 'TEST_Op', 'affectation_id' => (string) Str::uuid()]],
        ])->assertOk();
        $this->assertSame($affId, Maison::withoutGlobalScopes()->where('id', $h)->sole()->affectation_id);
        $this->assertSame($affId, Operateur::withoutGlobalScopes()->where('uuid', $o)->sole()->affectation_id);
    }

    public function test_suspension_reprise_cloture(): void
    {
        [$user, $agent] = $this->fieldAgent('ROLE_ENQUETEUR');
        $q = $this->quartier('Q1');
        $c = $this->carre($q, 'C1');
        $id = $this->affecter($agent, ['quartier_id' => $q->id])->json('data.id');
        $v1 = $this->as($user)->getJson('/api/v1/me/assignments')->json('data.version');

        $this->as($this->admin)->postJson("/api/v1/admin/affectations/{$id}/suspend", ['motif' => 'TEST'])->assertOk()->assertJsonPath('data.etat', 'suspendue');
        $me = $this->as($user)->getJson('/api/v1/me/assignments')->assertJsonPath('data.canCollect', false)->assertJsonPath('data.assignments.0.statut', 'Suspendue');
        $this->assertNotSame($v1, $me->json('data.version'));
        [, $r] = $this->menage($user, $q, $c);
        $r->assertJsonPath('data.results.0.reason', 'out_of_scope');
        // Une affectation suspendue occupe toujours l'agent.
        $this->affecter($agent, ['quartier_id' => $this->quartier('Q2')->id])->assertStatus(409);

        $this->as($this->admin)->postJson("/api/v1/admin/affectations/{$id}/resume")->assertOk();
        [$uuid] = $this->menage($user, $q, $c);
        $this->assertNotNull(Recensement::withoutGlobalScopes()->find($uuid));

        $this->as($this->admin)->postJson("/api/v1/admin/affectations/{$id}/complete")->assertOk()->assertJsonPath('data.etat', 'terminee');
        foreach (['resume', 'suspend', 'complete'] as $action) {
            $this->as($this->admin)->postJson("/api/v1/admin/affectations/{$id}/{$action}")->assertStatus(409);
        }
        $this->as($this->admin)->putJson("/api/v1/admin/affectations/{$id}", ['motif' => 'TEST_réécriture'])->assertStatus(409);
        $this->assertSame(4, AffectationHistorique::where('affectation_id', $id)->count());
        $this->assertNotNull(Recensement::withoutGlobalScopes()->find($uuid));
    }

    public function test_delete_revoque_sans_effacer(): void
    {
        [, $agent] = $this->fieldAgent('ROLE_ENQUETEUR');
        $id = $this->affecter($agent, ['quartier_id' => $this->quartier('Q1')->id])->json('data.id');
        $this->as($this->admin)->deleteJson("/api/v1/admin/affectations/{$id}")->assertOk();
        $this->assertSame('revoque', Affectation::findOrFail($id)->statut);
    }

    public function test_un_quartier_par_agent_plusieurs_agents_par_quartier_plusieurs_carres(): void
    {
        [, $a1] = $this->fieldAgent('ROLE_ENQUETEUR');
        [, $a2] = $this->fieldAgent('ROLE_ENQUETEUR');
        $q = $this->quartier('Q1');
        $autre = $this->quartier('Q2');
        [$c1, $c2, $cx] = [$this->carre($q, 'C1'), $this->carre($q, 'C2'), $this->carre($autre, 'CX')];

        $premier = $this->affecter($a1, ['quartier_id' => $q->id, 'carre_id' => $c1->id])->assertOk()->json('data.id');
        $this->affecter($a1, ['quartier_id' => $q->id, 'carre_id' => $c2->id])->assertOk();
        $this->affecter($a1, ['quartier_id' => $q->id, 'carre_id' => $c2->id])->assertStatus(409);
        $this->affecter($a1, ['quartier_id' => $q->id])->assertStatus(409);
        $this->affecter($a1, ['quartier_id' => $autre->id])->assertStatus(409)->assertJsonPath('code', 'conflict');
        $this->affecter($a2, ['quartier_id' => $q->id])->assertOk();
        $this->affecter($a2, ['quartier_id' => $q->id, 'carre_id' => $cx->id])->assertStatus(422);

        // Vers un autre quartier : les deux carrés sont clôturés ensemble.
        $this->as($this->admin)->postJson("/api/v1/admin/affectations/{$premier}/transfer", ['quartier_id' => $autre->id])->assertOk();
        $this->assertSame([$autre->id], Affectation::where('agent_id', $a1->id)->etat('active')->pluck('quartier_id')->all());
    }

    public function test_transfert_a_date_future_garde_l_ancienne_zone_jusque_la(): void
    {
        [$user, $agent] = $this->fieldAgent('ROLE_ENQUETEUR');
        $q1 = $this->quartier('Q1');
        $q2 = $this->quartier('Q2');
        $id = $this->affecter($agent, ['quartier_id' => $q1->id])->json('data.id');
        $this->travel(5)->seconds();
        $this->as($this->admin)->postJson("/api/v1/admin/affectations/{$id}/transfer", ['quartier_id' => $q2->id, 'date_effet' => now()->addDays(3)->toDateString()])
            ->assertOk()->assertJsonPath('data.etat', 'future');
        $avant = $this->as($user)->getJson('/api/v1/me/assignments')->assertJsonPath('data.active.quartier.id', $q1->id);
        $this->travel(4)->days();
        $apres = $this->as($user)->getJson('/api/v1/me/assignments')->assertJsonPath('data.active.quartier.id', $q2->id);
        $this->assertNotSame($avant->json('data.version'), $apres->json('data.version'));
    }

    public function test_un_agent_ne_voit_que_les_siennes_et_ne_gere_rien(): void
    {
        $q = $this->quartier('Q1');
        [$u1, $a1] = $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $q]]);
        [, $a2] = $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $q]]);
        $autre = $a2->affectations()->sole()->id;

        $ids = collect($this->as($u1)->getJson('/api/v1/me/assignments?agent_id='.$a2->id.'&user_id='.$a2->user_id)->json('data.assignments'))->pluck('id');
        $this->assertSame([$a1->affectations()->sole()->id], $ids->all());

        foreach ([['getJson', 'affectations'], ['getJson', "affectations/{$autre}"], ['getJson', "agents/{$a2->id}/affectations"],
            ['postJson', "agents/{$a1->id}/affectations"], ['postJson', "affectations/{$autre}/transfer"],
            ['postJson', "affectations/{$autre}/suspend"], ['deleteJson', "affectations/{$autre}"]] as [$m, $url]) {
            $this->as($u1)->{$m}('/api/v1/admin/'.$url)->assertForbidden();
        }
        $this->resetAuth();
        $this->actingAs($u1)->get(route('affectation.index'))->assertForbidden();
        $this->actingAs($u1)->post(route('affectation.store'), ['agent_id' => $a1->id, 'quartier_id' => $q->id])->assertForbidden();
    }

    public function test_responsable_non_admin_limite_a_son_perimetre(): void
    {
        $sien = $this->quartier('Q1');
        $autre = $this->quartier('Q2');
        [$chef, $agentChef] = $this->fieldAgent('ROLE_DELEGUE', [['quartier' => $sien]]);
        $this->donnerAccesAdministration($chef);
        [, $agent] = $this->fieldAgent('ROLE_ENQUETEUR');
        [, $ailleurs] = $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $autre]]);

        $this->actingAs($chef->fresh());
        $this->post(route('affectation.store'), ['agent_id' => $agent->id, 'quartier_id' => $autre->id])->assertSessionHasErrors('quartier_id');
        $this->post(route('affectation.store'), ['agent_id' => $agentChef->id, 'quartier_id' => $sien->id])->assertSessionHasErrors('agent_id');
        $this->get(route('affectation.show', $ailleurs->affectations()->sole()))->assertNotFound();
        $this->assertSame(0, $agent->affectations()->count());
        $this->post(route('affectation.store'), ['agent_id' => $agent->id, 'quartier_id' => $sien->id])->assertSessionHasNoErrors();
        $this->assertSame(1, $agent->affectations()->count());
    }

    public function test_ecrans_du_back_office(): void
    {
        $q = $this->quartier('Q1');
        $q2 = $this->quartier('Q2');
        $c = $this->carre($q2, 'C2');
        [, $agent] = $this->fieldAgent('ROLE_ENQUETEUR');
        $this->donnerAccesAdministration($this->admin);
        $this->actingAs($this->admin->fresh());
        $this->get(route('affectation.create', ['agent_id' => $agent->id]))->assertOk()->assertSee($q->nom);
        $this->post(route('affectation.store'), ['agent_id' => $agent->id, 'quartier_id' => $q->id, 'date_debut' => now()->toDateString()])->assertSessionHasNoErrors();
        $aff = $agent->affectations()->sole();
        $this->get(route('affectation.show', $aff))->assertOk()->assertSee('Création')->assertSee('Suspendre');
        $this->get(route('affectation.transfer.form', $aff))->assertOk()->assertSee('Nouveau quartier');
        $this->post(route('affectation.transfer', $aff), ['quartier_id' => $q2->id, 'carre_id' => $c->id, 'motif' => 'TEST_m'])->assertSessionHasNoErrors();
        $nouvelle = $agent->affectations()->etat('active')->sole();
        $this->get(route('affectation.show', $nouvelle))->assertOk()->assertSee('Zone précédente');
        $this->post(route('affectation.action', [$nouvelle, 'suspend']))->assertSessionHasNoErrors();
        $this->get(route('affectation.index', ['etat' => 'suspendue']))->assertOk()->assertSee($q2->nom)->assertSee($agent->matricule);
        $this->get(route('affectation.index', ['etat' => 'active']))->assertOk()->assertDontSee($agent->matricule);
        $this->get(route('affectation.supervision'))->assertOk()->assertSee('Aucun agent affecté');
        $this->get(route('agent.show', $agent))->assertOk()->assertSee('Suspendue');
        $this->get(route('agent.create'))->assertOk()->assertSee('Affecter plus tard');

        // Archivage : clôture tracée, au nom de l'administrateur.
        $this->delete(route('agent.destroy', $agent))->assertSessionHasNoErrors();
        $this->assertSame('termine', $nouvelle->fresh()->statut);
        $this->assertSame($this->admin->id, $nouvelle->historiques()->where('action', 'cloture')->sole()->user_id);
        $this->get(route('affectation.show', $nouvelle))->assertOk()->assertSee('archivé');
    }

    public function test_filtres_et_pagination_api(): void
    {
        $q = $this->quartier('Q1');
        foreach (range(1, 3) as $i) {
            $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $q]]);
        }
        $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $this->quartier('Q2')]]);
        $this->as($this->admin)->getJson("/api/v1/admin/affectations?quartier_id={$q->id}&etat=active&per_page=2")->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 3)->assertJsonPath('meta.last_page', 2);
        $this->as($this->admin)->getJson('/api/v1/admin/affectations?etat=inconnu')->assertStatus(422);
        $this->as($this->admin)->getJson('/api/v1/admin/affectations?au='.now()->subDays(9)->toDateString())->assertJsonPath('meta.total', 0);
    }

    public function test_historique_non_modifiable(): void
    {
        [, $agent] = $this->fieldAgent('ROLE_ENQUETEUR');
        $this->affecter($agent, ['quartier_id' => $this->quartier('Q1')->id]);
        $ligne = AffectationHistorique::firstOrFail();
        $this->expectException(\LogicException::class);
        $ligne->update(['motif' => 'TEST_falsifié']);
    }
}
