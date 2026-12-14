<?php

namespace Tests\Feature\Backend;

use App\Enums\MaisonStatut;
use App\Enums\OperateurStatut;
use App\Models\Agent;
use App\Models\Campagne;
use App\Models\Maison;
use App\Models\Operateur;
use App\Models\Parameters\Carre;
use App\Models\Parameters\CategorieOperateur;
use App\Models\Parameters\Fonction;
use App\Models\Parameters\Quartier;
use App\Models\Personne;
use App\Models\Recensement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Security\Concerns\CreatesSecurityActors;
use Tests\TestCase;

/**
 * BE-014 : les formulaires web d'habitat et d'opérateur écrivaient $request->all()
 * (statut et agents du circuit de validation forçables, fichiers écrits comme colonnes).
 */
class WebMassAssignmentTest extends TestCase
{
    use CreatesSecurityActors;
    use RefreshDatabase;

    private User $admin;

    private Quartier $quartier;

    private Carre $carre;

    private Agent $validateurForge;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');

        $this->admin = $this->makeUser('ROLE_ADMIN');
        $this->quartier = Quartier::create(['id' => (string) Str::uuid(), 'nom' => 'TEST_Q', 'code' => 'TEST-Q']);
        $this->carre = Carre::create([
            'id' => (string) Str::uuid(), 'quartier_id' => $this->quartier->id,
            'nom' => 'TEST_Carre', 'code' => 'TEST-C', 'slug' => 'test-carre',
        ]);
        $fonction = Fonction::create(['id' => (string) Str::uuid(), 'nom' => 'TEST_Val', 'code' => 'TEST-V', 'slug' => 'test-val']);
        $personne = Personne::create(['id' => (string) Str::uuid(), 'nom' => 'TEST_V', 'prenom' => 'TEST', 'genre' => 'M', 'email' => 'test_v@test.local']);
        $this->validateurForge = Agent::create([
            'id' => (string) Str::uuid(), 'personne_id' => $personne->id, 'fonction_id' => $fonction->id,
            'matricule' => 'TEST-VAL', 'statut' => 'actif',
        ]);
    }

    private function maisonPayload(array $extra = []): array
    {
        return array_merge([
            'numero_porte' => 12,
            'adresse' => 'TEST_Avenue 1',
            'carre_id' => $this->carre->id,
            'reference_cadastrale' => 'TEST-CAD-01',
            'nombre_hommes' => 2,
            'nombre_femmes' => 3,
            'nombre_enfants' => 1,
        ], $extra);
    }

    private function operateurPayload(array $extra = []): array
    {
        $campagne = Campagne::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'nom' => 'TEST_Campagne', 'slug' => 'test-campagne-'.Str::random(5),
        ]);
        $categorie = CategorieOperateur::create(['id' => (string) Str::uuid(), 'nom' => 'TEST_Cat', 'code' => 'TEST-CAT-'.Str::random(4), 'slug' => 'test-cat-'.Str::random(5)]);

        return array_merge([
            'nom_commercial' => 'TEST_Boutique',
            'nom_entreprise' => 'TEST_SARL',
            'promoteur_nom' => 'TEST_Nom',
            'promoteur_prenom' => 'TEST_Prenom',
            'telephone' => '66000000',
            'adresse' => 'TEST_Marché',
            'categorie_id' => $categorie->id,
            'campagne_id' => $campagne->id,
            'quartier_id' => $this->quartier->id,
            'carre_id' => $this->carre->id,
            'effectif_hommes' => 2,
            'effectif_femmes' => 1,
            'effectif_total' => 3,
            'effectif_permanents' => 3,
            'effectif_temporaires' => 0,
        ], $extra);
    }

    public function test_creation_habitat_ignore_statut_et_validateur_forges(): void
    {
        $this->actingAs($this->admin)
            ->post('/maison', $this->maisonPayload(['statut' => 'valide', 'validateur_id' => $this->validateurForge->id, 'controleur_id' => $this->validateurForge->id]))
            ->assertRedirect();

        $maison = Maison::where('reference_cadastrale', 'TEST-CAD-01')->firstOrFail();
        $this->assertSame(MaisonStatut::BROUILLON, $maison->statut);
        $this->assertNull($maison->validateur_id);
        $this->assertNull($maison->controleur_id);
    }

    public function test_modification_habitat_ne_change_pas_le_statut(): void
    {
        $this->actingAs($this->admin)->post('/maison', $this->maisonPayload())->assertRedirect();
        $maison = Maison::where('reference_cadastrale', 'TEST-CAD-01')->firstOrFail();

        $this->actingAs($this->admin)
            ->put("/maison/{$maison->id}", $this->maisonPayload(['adresse' => 'TEST_Avenue 2', 'statut' => 'valide', 'validateur_id' => $this->validateurForge->id]))
            ->assertRedirect();

        $maison->refresh();
        $this->assertSame('TEST_Avenue 2', $maison->adresse);
        $this->assertSame(MaisonStatut::BROUILLON, $maison->statut);
        $this->assertNull($maison->validateur_id);
    }

    public function test_creation_operateur_avec_photo_et_champs_forges(): void
    {
        $this->actingAs($this->admin)
            ->post('/operateur', $this->operateurPayload([
                'statut' => 'valide',
                'validateur_id' => $this->validateurForge->id,
                'enqueteur_id' => $this->validateurForge->id,
                'photo_commerce' => UploadedFile::fake()->image('TEST_photo.jpg'),
            ]))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $op = Operateur::where('nom_commercial', 'TEST_Boutique')->firstOrFail();
        $this->assertSame(OperateurStatut::BROUILLON, $op->statut);
        $this->assertNull($op->validateur_id);
        $this->assertNotSame($this->validateurForge->id, $op->enqueteur_id);
        $this->assertSame('66000000', $op->telephone);
        $this->assertSame(1, $op->getMedia('photos_commerce')->count());
    }

    public function test_modification_operateur_ne_change_pas_le_statut(): void
    {
        $payload = $this->operateurPayload();
        $this->actingAs($this->admin)->post('/operateur', $payload)->assertRedirect();
        $op = Operateur::where('nom_commercial', 'TEST_Boutique')->firstOrFail();

        $this->actingAs($this->admin)
            ->put("/operateur/{$op->id}", array_merge($payload, ['nom_commercial' => 'TEST_Boutique2', 'statut' => 'valide', 'validateur_id' => $this->validateurForge->id]))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $op->refresh();
        $this->assertSame('TEST_Boutique2', $op->nom_commercial);
        $this->assertSame(OperateurStatut::BROUILLON, $op->statut);
        $this->assertNull($op->validateur_id);
    }

    public function test_modeles_refusent_l_affectation_de_masse_des_agents_du_circuit(): void
    {
        $rec = new Recensement;
        $rec->fill(['chef_nom' => 'TEST_Chef', 'validateur_id' => 'x', 'controleur_id' => 'y', 'enqueteur_id' => 'z']);
        $this->assertSame('TEST_Chef', $rec->chef_nom);
        $this->assertNull($rec->validateur_id);
        $this->assertNull($rec->controleur_id);
        $this->assertNull($rec->enqueteur_id);

        $op = new Operateur;
        $op->fill(['nom_commercial' => 'TEST_Op', 'validateur_id' => 'x', 'enqueteur_id' => 'z']);
        $this->assertSame('TEST_Op', $op->nom_commercial);
        $this->assertNull($op->validateur_id);
        $this->assertNull($op->enqueteur_id);
    }
}
