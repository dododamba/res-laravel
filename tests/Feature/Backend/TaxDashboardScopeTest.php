<?php

namespace Tests\Feature\Backend;

use App\Enums\TaxeStatut;
use App\Models\Operateur;
use App\Models\PaiementTaxe;
use App\Models\Taxe;
use App\Models\TaxeOperateur;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Security\Concerns\CreatesSecurityActors;
use Tests\TestCase;

/**
 * SEC-027 : GET /mobile/tax-dashboard — un non-administrateur sans fiche agent ne reçoit plus les
 * totaux de toute la commune (périmètre vide) ; l'administrateur garde la vue communale.
 */
class TaxDashboardScopeTest extends TestCase
{
    use CreatesSecurityActors;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $op = Operateur::create(['id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'nom_commercial' => 'TEST_Op_Dash']);
        $taxe = Taxe::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'code' => 'TEST-TD', 'nom' => 'TEST_Taxe',
            'montant' => 1000, 'mode_calcul' => 'fixe', 'periodicite' => 'annuelle', 'actif' => true,
        ]);
        $taxeOp = TaxeOperateur::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'operateur_id' => $op->id, 'taxe_id' => $taxe->id,
            'annee_fiscale' => (int) now()->year, 'montant_attendu' => 1000, 'montant_paye' => 0, 'reste_a_payer' => 1000,
            'date_limite' => now()->endOfYear(), 'statut' => TaxeStatut::A_PAYER,
        ]);
        PaiementTaxe::create(['taxe_operateur_id' => $taxeOp->id, 'date_paiement' => now(), 'montant' => 700, 'mode_paiement' => 'Espèces']);
    }

    public function test_non_admin_sans_fiche_agent_ne_voit_pas_les_totaux_communaux(): void
    {
        $user = $this->makeUser('ROLE_ENQUETEUR');

        $this->actingAs($user, 'sanctum')->getJson('/api/v1/mobile/tax-dashboard')
            ->assertOk()
            ->assertJsonPath('data.agent_nom', null)
            ->assertJsonPath('data.kpis.total_encaisse', 0)
            ->assertJsonPath('data.kpis.nombre_paiements', 0)
            ->assertJsonPath('data.kpis.collecte_du_jour', 0)
            ->assertJsonPath('data.kpis.collecte_du_mois', 0);
    }

    public function test_admin_garde_la_vue_communale(): void
    {
        $admin = $this->makeUser('ROLE_ADMIN');

        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/mobile/tax-dashboard')
            ->assertOk()
            ->assertJsonPath('data.kpis.total_encaisse', 700)
            ->assertJsonPath('data.kpis.nombre_paiements', 1);
    }
}
