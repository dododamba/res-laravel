<?php

namespace Tests\Feature\Security;

use App\Models\Maison;
use App\Models\Operateur;
use App\Models\Parameters\Carre;
use App\Models\Parameters\Quartier;
use App\Models\Recensement;
use App\Models\User;
use App\Services\Authorization\RecordWriteAuthorization;
use App\Services\Authorization\WriteDecision;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Security\Concerns\CreatesFieldAgents;
use Tests\TestCase;

/**
 * SEC-004 — contrôle d'écriture des fiches terrain (brique RecordWriteAuthorization + garde
 * transitoire dans SyncApiController::push). Deux agents TEST_ à périmètres distincts :
 *  - A : affecté au CARRÉ C1 du quartier Q1 (granularité carré, BE-015) ;
 *  - B : affecté au QUARTIER Q2 entier.
 * Tests par HTTP (BE-017 : le scope global est coupé en console).
 */
class SyncWriteAuthorizationTest extends TestCase
{
    use CreatesFieldAgents, RefreshDatabase;

    private Quartier $q1;

    private Quartier $q2;

    private Carre $c1;

    private Carre $c1bis;

    private Carre $c2;

    private User $userA;

    private User $userB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->q1 = $this->quartier('Q1');
        $this->q2 = $this->quartier('Q2');
        $this->c1 = $this->carre($this->q1, 'C1');
        $this->c1bis = $this->carre($this->q1, 'C1bis');
        $this->c2 = $this->carre($this->q2, 'C2');

        [$this->userA] = $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $this->q1, 'carre' => $this->c1]]);
        [$this->userB] = $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $this->q2]]);
    }

    private function menage(?Quartier $q, ?Carre $c, array $extra = []): array
    {
        return array_merge([
            'uuid' => (string) Str::uuid(),
            'chefNom' => 'TEST_Chef',
            'telephonePrincipal' => '06'.random_int(10000000, 99999999),
            'adresse' => 'TEST_Rue '.Str::random(6),
            'quartierId' => $q?->id,
            'carreId' => $c?->id,
        ], $extra);
    }

    private function push(User $user, array $body)
    {
        $this->resetAuth();

        return $this->actingAs($user, 'sanctum')->postJson('/api/v1/sync', $body);
    }

    public function test_agent_ecrit_dans_son_carre(): void
    {
        $m = $this->menage($this->q1, $this->c1);

        $this->push($this->userA, ['menages' => [$m]])->assertOk()->assertJsonPath('data.recensements.0', $m['uuid']);
        $this->assertSame($this->userA->agent->id, Recensement::withoutGlobalScopes()->find($m['uuid'])->enqueteur_id);
    }

    public function test_affectation_au_carre_n_ouvre_pas_les_autres_carres_du_quartier(): void
    {
        $m = $this->menage($this->q1, $this->c1bis);

        $this->push($this->userA, ['menages' => [$m]])->assertStatus(207)->assertJsonCount(0, 'data.recensements');
        $this->assertNull(Recensement::withoutGlobalScopes()->find($m['uuid']));
    }

    public function test_affectation_au_quartier_ouvre_ses_carres(): void
    {
        $m = $this->menage($this->q2, $this->c2);

        $this->push($this->userB, ['menages' => [$m]])->assertOk();
        $this->assertNotNull(Recensement::withoutGlobalScopes()->find($m['uuid']));
    }

    public function test_fiche_hors_zone_refusee_les_autres_fiches_du_lot_acceptees(): void
    {
        $ok = $this->menage($this->q1, $this->c1);
        $ko = $this->menage($this->q2, $this->c2);

        $res = $this->push($this->userA, ['menages' => [$ok, $ko]])->assertStatus(207);
        $res->assertJsonPath('data.recensements', [$ok['uuid']]);
        $this->assertStringContainsString("n'est pas dans votre zone", implode(' ', $res->json('errors')));
        $this->assertNull(Recensement::withoutGlobalScopes()->find($ko['uuid']));
    }

    public function test_dec041_quartier_et_carre_obligatoires_sans_repli_carre_first(): void
    {
        $sansCarre = $this->menage($this->q1, null);
        $sansRien = $this->menage(null, null);

        $res = $this->push($this->userA, ['menages' => [$sansCarre, $sansRien]])->assertStatus(207);
        $res->assertJsonCount(0, 'data.recensements');
        $this->assertStringContainsString('obligatoires', implode(' ', $res->json('errors')));
        $this->assertSame(0, Recensement::withoutGlobalScopes()->count());

        // Même règle pour un administrateur (règle de donnée, pas de périmètre).
        $admin = $this->makeUser('ROLE_ADMIN');
        $this->push($admin, ['menages' => [$this->menage(null, null)]])->assertStatus(207);
        $this->assertSame(0, Recensement::withoutGlobalScopes()->count());
    }

    public function test_carre_hors_du_quartier_indique_refuse(): void
    {
        $m = $this->menage($this->q2, $this->c1); // C1 appartient à Q1

        $res = $this->push($this->userA, ['menages' => [$m]])->assertStatus(207);
        $this->assertStringContainsString("n'appartient pas au quartier", implode(' ', $res->json('errors')));
        $this->assertNull(Recensement::withoutGlobalScopes()->find($m['uuid']));
    }

    public function test_fiche_existante_d_une_autre_zone_non_ecrasee(): void
    {
        $m = $this->menage($this->q2, $this->c2, ['chefNom' => 'TEST_Original']);
        $this->push($this->userB, ['menages' => [$m]])->assertOk();

        // A renvoie le même uuid en le « déplaçant » dans son carré : refus, fiche intacte.
        $hijack = array_merge($m, ['quartierId' => $this->q1->id, 'carreId' => $this->c1->id, 'chefNom' => 'TEST_Pirate']);
        $res = $this->push($this->userA, ['menages' => [$hijack]])->assertStatus(207);
        $this->assertStringContainsString('hors de votre zone', implode(' ', $res->json('errors')));

        $fresh = Recensement::withoutGlobalScopes()->find($m['uuid']);
        $this->assertSame('TEST_Original', $fresh->chef_nom);
        $this->assertSame($this->userB->agent->id, $fresh->enqueteur_id);
        $this->assertSame((string) $this->c2->id, (string) $fresh->carre_id);
    }

    public function test_fiche_d_un_autre_enqueteur_de_la_meme_zone_non_reattribuee(): void
    {
        [$userA2] = $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $this->q1, 'carre' => $this->c1]]);
        $m = $this->menage($this->q1, $this->c1, ['chefNom' => 'TEST_Original']);
        $this->push($this->userA, ['menages' => [$m]])->assertOk();

        $res = $this->push($userA2, ['menages' => [array_merge($m, ['chefNom' => 'TEST_Autre'])]])->assertStatus(207);
        $this->assertStringContainsString('autre enquêteur', implode(' ', $res->json('errors')));
        $fresh = Recensement::withoutGlobalScopes()->find($m['uuid']);
        $this->assertSame('TEST_Original', $fresh->chef_nom);
        $this->assertSame($this->userA->agent->id, $fresh->enqueteur_id);

        // Le propriétaire peut renvoyer sa fiche (rejeu / correction).
        $this->push($this->userA, ['menages' => [array_merge($m, ['chefNom' => 'TEST_Corrige'])]])->assertOk();
        $this->assertSame('TEST_Corrige', Recensement::withoutGlobalScopes()->find($m['uuid'])->chef_nom);
    }

    public function test_roles_lecture_seule_refuses(): void
    {
        foreach (['ROLE_CHEF_CARRE', 'ROLE_DELEGUE'] as $slug) {
            [$lecteur] = $this->fieldAgent($slug, [['quartier' => $this->q1, 'carre' => $this->c1]]);
            $m = $this->menage($this->q1, $this->c1);

            $res = $this->push($lecteur, ['menages' => [$m]])->assertStatus(207);
            $this->assertStringContainsString('Votre rôle ne permet pas', implode(' ', $res->json('errors')), $slug);
            $this->assertNull(Recensement::withoutGlobalScopes()->find($m['uuid']), $slug);
        }
    }

    public function test_agent_sans_affectation_active_refuse(): void
    {
        [$sansAff] = $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $this->q1, 'carre' => $this->c1, 'date_fin' => now()->subDay()]]);
        $m = $this->menage($this->q1, $this->c1);

        $this->push($sansAff, ['menages' => [$m]])->assertStatus(207);
        $this->assertNull(Recensement::withoutGlobalScopes()->find($m['uuid']));
    }

    public function test_administrateur_ecrit_partout_avec_localisation_valide(): void
    {
        $admin = $this->makeUser('ROLE_ADMIN');
        $m = $this->menage($this->q2, $this->c2);

        $this->push($admin, ['menages' => [$m]])->assertOk();
        $this->assertNotNull(Recensement::withoutGlobalScopes()->find($m['uuid']));
    }

    public function test_habitat_et_operateur_soumis_aux_memes_regles(): void
    {
        $habitatOk = ['uuid' => (string) Str::uuid(), 'numero_porte' => 'TEST_1', 'adresse' => 'TEST_Rue H', 'quartier_id' => $this->q1->id, 'carre_id' => $this->c1->id];
        $habitatKo = ['uuid' => (string) Str::uuid(), 'numero_porte' => 'TEST_2', 'adresse' => 'TEST_Rue H', 'quartier_id' => $this->q2->id, 'carre_id' => $this->c2->id];
        $opOk = ['uuid' => (string) Str::uuid(), 'nomCommercial' => 'TEST_OpOk', 'raisonSociale' => '', 'quartierId' => $this->q1->id, 'carreId' => $this->c1->id];
        $opKo = ['uuid' => (string) Str::uuid(), 'nomCommercial' => 'TEST_OpKo', 'raisonSociale' => '', 'quartierId' => $this->q1->id, 'carreId' => $this->c1bis->id];

        $res = $this->push($this->userA, ['habitats' => [$habitatOk, $habitatKo], 'operateurs' => [$opOk, $opKo]])->assertStatus(207);
        $res->assertJsonPath('data.maisons', [$habitatOk['uuid']])->assertJsonPath('data.operateurs', [$opOk['uuid']]);
        $this->assertNull(Maison::withoutGlobalScopes()->find($habitatKo['uuid']));
        $this->assertNull(Operateur::withoutGlobalScopes()->find($opKo['uuid']));
    }

    public function test_decisions_et_codes_de_la_brique(): void
    {
        $auth = app(RecordWriteAuthorization::class);
        [$chef] = $this->fieldAgent('ROLE_CHEF_CARRE', [['quartier' => $this->q1, 'carre' => $this->c1]]);

        $cases = [
            [$auth->canWriteRecord($this->userA, $this->q1->id, $this->c1->id), null, null, null],
            [$auth->canWriteRecord($this->userA, $this->q1->id, null), WriteDecision::LOCATION_REQUIRED, 'validation', 'rejected'],
            [$auth->canWriteRecord($this->userA, $this->q1->id, (string) Str::uuid()), WriteDecision::UNKNOWN_LOCATION, 'validation', 'rejected'],
            [$auth->canWriteRecord($this->userA, $this->q2->id, $this->c1->id), WriteDecision::CARRE_NOT_IN_QUARTIER, 'validation', 'rejected'],
            [$auth->canWriteRecord($this->userA, $this->q1->id, $this->c1bis->id), WriteDecision::OUT_OF_SCOPE, 'out_of_scope', 'rejected'],
            [$auth->canWriteRecord($chef, $this->q1->id, $this->c1->id), WriteDecision::FORBIDDEN_ROLE, 'forbidden_role', 'rejected'],
            [$auth->canWriteRecord(null, $this->q1->id, $this->c1->id), WriteDecision::UNAUTHENTICATED, 'forbidden_role', 'rejected'],
        ];
        foreach ($cases as $i => [$d, $code, $reason, $status]) {
            $this->assertSame($code, $d->code, "cas $i");
            $this->assertSame($reason, $d->reason(), "cas $i");
            $this->assertSame($status, $d->syncStatus(), "cas $i");
        }

        $other = new Recensement(['quartier_id' => $this->q1->id, 'carre_id' => $this->c1->id]);
        $other->enqueteur_id = (string) Str::uuid();
        $d = $auth->canWriteRecord($this->userA, $this->q1->id, $this->c1->id, $other);
        $this->assertSame(WriteDecision::OWNED_BY_OTHER_AGENT, $d->code);
        $this->assertSame('conflict', $d->syncStatus());
        $this->assertSame(409, $d->httpStatus());

        $this->assertSame(422, $auth->canWriteRecord($this->userA, null, null)->httpStatus());
        $this->assertSame(403, $auth->canWriteRecord($this->userA, $this->q2->id, $this->c2->id)->httpStatus());
    }
}
