<?php

namespace Tests\Feature\Security;

use App\Models\Campagne;
use App\Models\Operateur;
use App\Models\Parameters\Carre;
use App\Models\Parameters\CategorieOperateur;
use App\Models\Parameters\Quartier;
use App\Models\Recensement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tests\Feature\Security\Concerns\CreatesFieldAgents;
use Tests\TestCase;

/**
 * SEC-024 — back-office web : création, modification et archivage des fiches opérateur et
 * ménage soumis à OperateurPolicy / RecensementPolicy (rôle, zone, propriétaire). Par HTTP.
 */
class WebFieldRecordPolicyTest extends TestCase
{
    use CreatesFieldAgents, RefreshDatabase;

    private Quartier $q1;

    private Quartier $q2;

    private Carre $c1;

    private Carre $c2;

    private User $agentA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->q1 = $this->quartier('Q1');
        $this->q2 = $this->quartier('Q2');
        $this->c1 = $this->carre($this->q1, 'C1');
        $this->c2 = $this->carre($this->q2, 'C2');
        [$this->agentA] = $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $this->q1, 'carre' => $this->c1]]);
    }

    private function operateurPayload(Quartier $q, Carre $c, array $extra = []): array
    {
        $campagne = Campagne::create(['id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'nom' => 'TEST_Campagne', 'slug' => 'test-campagne-'.Str::random(5)]);
        $categorie = CategorieOperateur::create(['id' => (string) Str::uuid(), 'nom' => 'TEST_Cat', 'code' => 'TEST-CAT-'.Str::random(4), 'slug' => 'test-cat-'.Str::random(5)]);

        return array_merge([
            'nom_commercial' => 'TEST_Boutique '.Str::random(4), 'nom_entreprise' => 'TEST_SARL', 'promoteur_nom' => 'TEST_Nom',
            'promoteur_prenom' => 'TEST_Prenom', 'telephone' => '66000000', 'adresse' => 'TEST_Marché',
            'categorie_id' => $categorie->id, 'campagne_id' => $campagne->id, 'quartier_id' => $q->id, 'carre_id' => $c->id,
            'effectif_hommes' => 2, 'effectif_femmes' => 1, 'effectif_total' => 3, 'effectif_permanents' => 3, 'effectif_temporaires' => 0,
        ], $extra);
    }

    private function operateurExistant(Quartier $q, Carre $c, ?string $enqueteurId): Operateur
    {
        $op = Operateur::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'nom_commercial' => 'TEST_Existant '.Str::random(4),
            'nom_entreprise' => 'TEST_SARL', 'quartier_id' => $q->id, 'carre_id' => $c->id, 'effectif_total' => 1,
        ]);
        $op->forceFill(['enqueteur_id' => $enqueteurId])->save();

        return $op;
    }

    public function test_enqueteur_cree_un_operateur_dans_sa_zone(): void
    {
        $payload = $this->operateurPayload($this->q1, $this->c1);

        $this->actingAs($this->agentA)->post('/operateur', $payload)->assertRedirect();
        $this->assertSame(1, Operateur::withoutGlobalScopes()->where('nom_commercial', $payload['nom_commercial'])->count());
    }

    public function test_enqueteur_ne_cree_pas_hors_zone(): void
    {
        $payload = $this->operateurPayload($this->q2, $this->c2);

        $this->actingAs($this->agentA)->post('/operateur', $payload)->assertForbidden();
        $this->assertSame(0, Operateur::withoutGlobalScopes()->where('nom_commercial', $payload['nom_commercial'])->count());
    }

    public function test_roles_sans_droit_d_ecriture_refuses(): void
    {
        foreach (['ROLE_CHEF_CARRE', 'ROLE_DELEGUE', 'ROLE_TEST_SANS_DROIT'] as $slug) {
            [$user] = $this->fieldAgent($slug, [['quartier' => $this->q1, 'carre' => $this->c1]]);
            $payload = $this->operateurPayload($this->q1, $this->c1);

            $this->actingAs($user)->get('/operateur/create')->assertForbidden();
            $this->actingAs($user)->post('/operateur', $payload)->assertForbidden();
            $this->assertSame(0, Operateur::withoutGlobalScopes()->where('nom_commercial', $payload['nom_commercial'])->count(), $slug);
        }
    }

    public function test_modification_reservee_au_proprietaire_dans_sa_zone(): void
    {
        $mien = $this->operateurExistant($this->q1, $this->c1, $this->agentA->agent->id);
        [, $agentA2] = $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $this->q1, 'carre' => $this->c1]]);
        $autre = $this->operateurExistant($this->q1, $this->c1, $agentA2->id);

        $this->actingAs($this->agentA)->get("/operateur/{$mien->id}/edit")->assertOk();
        $this->actingAs($this->agentA)->put("/operateur/{$mien->id}", $this->operateurPayload($this->q1, $this->c1, ['nom_commercial' => 'TEST_Renomme']))->assertRedirect();
        $this->assertSame('TEST_Renomme', $mien->fresh()->nom_commercial);

        // Déplacer sa fiche hors de sa zone : refusé.
        $this->actingAs($this->agentA)->put("/operateur/{$mien->id}", $this->operateurPayload($this->q2, $this->c2))->assertForbidden();
        $this->assertSame((string) $this->c1->id, (string) Operateur::withoutGlobalScopes()->find($mien->id)->carre_id);

        // Fiche d'un autre enquêteur : refusé.
        $this->actingAs($this->agentA)->get("/operateur/{$autre->id}/edit")->assertForbidden();
        $this->actingAs($this->agentA)->put("/operateur/{$autre->id}", $this->operateurPayload($this->q1, $this->c1, ['nom_commercial' => 'TEST_Pirate']))->assertForbidden();
        $this->assertNotSame('TEST_Pirate', Operateur::withoutGlobalScopes()->find($autre->id)->nom_commercial);
    }

    public function test_archivage_reserve_aux_administrateurs(): void
    {
        $mien = $this->operateurExistant($this->q1, $this->c1, $this->agentA->agent->id);

        $this->actingAs($this->agentA)->delete("/operateur/{$mien->id}")->assertForbidden();
        $this->assertNotNull(Operateur::find($mien->id));

        $this->actingAs($this->makeUser('ROLE_ADMIN'))->delete("/operateur/{$mien->id}")->assertRedirect();
        $this->assertNull(Operateur::find($mien->id));
    }

    public function test_recensement_policy_meme_regles(): void
    {
        [$chef] = $this->fieldAgent('ROLE_CHEF_CARRE', [['quartier' => $this->q1, 'carre' => $this->c1]]);
        $rec = new Recensement(['quartier_id' => $this->q1->id, 'carre_id' => $this->c1->id]);
        $rec->enqueteur_id = $this->agentA->agent->id;

        $this->assertTrue(Gate::forUser($this->agentA)->allows('create', [Recensement::class, $this->q1->id, $this->c1->id]));
        $this->assertFalse(Gate::forUser($this->agentA)->allows('create', [Recensement::class, $this->q2->id, $this->c2->id]));
        $this->assertFalse(Gate::forUser($this->agentA)->allows('create', [Recensement::class, null, null]));
        $this->assertFalse(Gate::forUser($chef)->allows('create', Recensement::class));
        $this->assertTrue(Gate::forUser($this->agentA)->allows('update', $rec));
        $this->assertFalse(Gate::forUser($this->agentA)->allows('update', [$rec, $this->q2->id, $this->c2->id]));
        $this->assertFalse(Gate::forUser($this->agentA)->allows('delete', $rec));
        $this->assertTrue(Gate::forUser($this->makeUser('ROLE_ADMIN'))->allows('delete', $rec));

    }
}
