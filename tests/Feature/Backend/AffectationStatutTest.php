<?php

namespace Tests\Feature\Backend;

use App\Enums\TaxeStatut;
use App\Models\Affectation;
use App\Models\Agent;
use App\Models\Operateur;
use App\Models\PaiementTaxe;
use App\Models\Parameters\Fonction;
use App\Models\Parameters\Quartier;
use App\Models\Personne;
use App\Models\Taxe;
use App\Models\TaxeOperateur;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * BE-003 : une affectation créée par l'application porte le statut « actif »
 * (défaut de la colonne). L'agent ainsi affecté doit pouvoir encaisser.
 */
class AffectationStatutTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Agent $agent;

    private Fonction $fonction;

    private Quartier $quartier;

    private TaxeOperateur $taxeOp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->quartier = Quartier::create(['id' => 31, 'nom' => 'TEST_Quartier', 'code' => 'TEST-Q31']);
        $personne = Personne::create([
            'id' => (string) Str::uuid(), 'nom' => 'TEST_Agent', 'prenom' => 'TEST', 'genre' => 'M',
            'email' => 'test_be003_personne@test.local',
        ]);
        $this->fonction = Fonction::create([
            'id' => (string) Str::uuid(), 'nom' => 'TEST_Enqueteur', 'code' => 'TEST-ENQ', 'slug' => 'test-enqueteur',
        ]);
        $this->user = User::create([
            'name' => 'TEST_be003', 'email' => 'test_be003@test.local', 'password' => bcrypt('TEST_password'),
        ]);
        $this->agent = Agent::create([
            'id' => (string) Str::uuid(), 'personne_id' => $personne->id, 'fonction_id' => $this->fonction->id,
            'matricule' => 'TEST-AG-BE003', 'statut' => 'actif', 'user_id' => $this->user->id,
        ]);
        $operateur = Operateur::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(),
            'nom_commercial' => 'TEST_Boutique', 'quartier_id' => $this->quartier->id,
        ]);
        $taxe = Taxe::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'code' => 'TEST-PAT',
            'nom' => 'TEST_Patente', 'montant' => 50000, 'mode_calcul' => 'fixe', 'periodicite' => 'annuelle', 'actif' => true,
        ]);
        $this->taxeOp = TaxeOperateur::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'operateur_id' => $operateur->id,
            'taxe_id' => $taxe->id, 'annee_fiscale' => 2026, 'montant_attendu' => 50000, 'montant_paye' => 0,
            'reste_a_payer' => 50000, 'date_limite' => now()->addDays(30), 'statut' => TaxeStatut::A_PAYER,
        ]);
    }

    private function affecter(array $attributes = []): Affectation
    {
        // Pas de « statut » explicite : on prend la valeur par défaut de la colonne, celle de l'application.
        return Affectation::create(array_merge([
            'agent_id' => $this->agent->id,
            'fonction_id' => $this->fonction->id,
            'quartier_id' => $this->quartier->id,
            'date_debut' => now()->subDay(),
        ], $attributes))->fresh();
    }

    private function payer()
    {
        return $this->actingAs($this->user, 'sanctum')->postJson('/api/v1/tax-payments', [
            'uuid' => (string) Str::uuid(),
            'taxe_operateur_id' => $this->taxeOp->id,
            'montant' => 10000,
            'mode_paiement' => 'Espèces',
        ]);
    }

    public function test_affectation_creee_par_defaut_est_active_et_permet_l_encaissement(): void
    {
        $affectation = $this->affecter();
        $this->assertSame(Affectation::STATUT_ACTIF, $affectation->statut);
        $this->assertSame(1, $this->agent->affectationsActives()->count());

        $this->payer()->assertStatus(201)->assertJsonPath('data.reste_a_payer', 40000);
    }

    public function test_affectation_terminee_ne_permet_pas_l_encaissement(): void
    {
        $this->affecter(['statut' => 'termine']);
        $this->assertSame(0, $this->agent->affectationsActives()->count());

        // QA-005 (a11, V3 Lot 1-2) : ancien 422 → 403 `forbidden` (contrat gelé §3.9, SEC-005 :
        // « opérateur hors périmètre de l'agent → 403 forbidden », appliqué depuis V3 Lot 1-2).
        $this->payer()->assertStatus(403)->assertJsonPath('code', 'forbidden');
        $this->assertSame(0.0, (float) $this->taxeOp->fresh()->montant_paye);
        $this->assertSame(0, PaiementTaxe::query()->withoutGlobalScopes()->count());
    }

    public function test_affectation_active_a_date_de_debut_future_ne_permet_pas_l_encaissement(): void
    {
        // BE-032 (a11, cas limite) : statut « actif » mais pas encore commencée.
        $this->affecter(['date_debut' => now()->addDays(3)]);
        $this->assertSame(0, $this->agent->affectationsActives()->count());

        $this->payer()->assertStatus(403)->assertJsonPath('code', 'forbidden');
        $this->assertSame(0.0, (float) $this->taxeOp->fresh()->montant_paye);
    }
}
