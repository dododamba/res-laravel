<?php

namespace Tests\Feature\Security;

use App\Enums\TaxeStatut;
use App\Http\Controllers\Api\v1\FiscalDashboardApiController;
use App\Http\Controllers\Api\v1\PaiementApiController;
use App\Http\Controllers\Api\v1\RecouvrementApiController;
use App\Models\Exoneration;
use App\Models\Operateur;
use App\Models\PaiementTaxe;
use App\Models\Parameters\Quartier;
use App\Models\Recouvrement;
use App\Models\Taxe;
use App\Models\TaxeOperateur;
use App\Models\User;
use App\Services\AgentScopeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tests\Feature\Security\Concerns\CreatesFieldAgents;
use Tests\TestCase;

/**
 * SEC-006 — listes et totaux fiscaux cloisonnés au périmètre de l'appelant (admins : commune).
 *
 * Ces routes sont aujourd'hui réservées aux administrateurs (admin.api, SEC-003) : un agent reçoit
 * 403 (couvert par FiscalCatalogAuthorizationTest). Le filtre est une défense en profondeur, testée
 * en appelant les contrôleurs avec un agent authentifié.
 */
class FiscalListScopeTest extends TestCase
{
    use CreatesFieldAgents, RefreshDatabase;

    private User $agentQ2;

    protected function setUp(): void
    {
        parent::setUp();

        $q1 = $this->quartier('Q1');
        $q2 = $this->quartier('Q2');
        [$this->agentQ2] = $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $q2]]);

        $taxe = Taxe::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'code' => 'TEST_T', 'nom' => 'TEST_T',
            'montant' => 1000, 'mode_calcul' => 'fixe', 'periodicite' => 'annuelle', 'actif' => true,
        ]);

        foreach ([[$q1, 70000], [$q2, 30000]] as [$q, $montant]) {
            $this->creance($q, $taxe, $montant);
        }
    }

    private function creance(Quartier $q, Taxe $taxe, int $montant): void
    {
        $op = Operateur::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'nom_commercial' => 'TEST_Op '.$q->nom,
            'nom_entreprise' => 'TEST_SARL', 'quartier_id' => $q->id, 'effectif_total' => 1,
        ]);
        $taxeOp = TaxeOperateur::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'operateur_id' => $op->id, 'taxe_id' => $taxe->id,
            'annee_fiscale' => (int) date('Y'), 'montant_attendu' => $montant, 'montant_paye' => 0, 'reste_a_payer' => $montant,
            'date_limite' => now()->addDays(30), 'statut' => TaxeStatut::A_PAYER,
        ]);
        PaiementTaxe::create([
            'id' => $id = (string) Str::uuid(), 'uuid' => $id, 'taxe_operateur_id' => $taxeOp->id, 'date_paiement' => now(),
            'montant' => $montant / 10, 'mode_paiement' => 'Espèces', 'numero_recu' => 'TEST_'.Str::random(8), 'statut' => 'valide',
        ]);
        Recouvrement::create(['taxe_operateur_id' => $taxeOp->id, 'date_relance' => now(), 'commentaires' => 'TEST_relance']);
        Exoneration::create([
            'taxe_operateur_id' => $taxeOp->id, 'motif' => 'TEST_motif', 'autorite' => 'TEST_autorite',
            'date_exoneration' => now(), 'montant_exonere' => $montant / 100,
        ]);
    }

    public function test_listes_et_totaux_restreints_au_perimetre_de_l_agent(): void
    {
        $this->actingAs($this->agentQ2);
        $request = Request::create('/api/v1/paiements');

        $this->assertSame(1, app(PaiementApiController::class)->index($request)->getData(true)['data']['total']);
        $this->assertSame(1, app(RecouvrementApiController::class)->index($request)->getData(true)['data']['total']);
        $this->assertSame(1, app(AgentScopeService::class)->applyScope(Exoneration::query(), Exoneration::class)->count());

        $stats = app(FiscalDashboardApiController::class)->getDashboardStats($request)->getData(true)['data'];
        $this->assertEquals(30000, $stats['montant_attendu']);
        $this->assertEquals(3000, $stats['paiements_aujourdhui']);
        $this->assertEquals(300, $stats['total_exonerations']);
        $this->assertSame(1, $stats['total_operateurs']);
    }

    public function test_administrateur_voit_toute_la_commune(): void
    {
        $this->actingAs($this->makeUser('ROLE_ADMIN'));
        $request = Request::create('/api/v1/paiements');

        $this->assertSame(2, app(PaiementApiController::class)->index($request)->getData(true)['data']['total']);
        $this->assertSame(2, app(RecouvrementApiController::class)->index($request)->getData(true)['data']['total']);

        $stats = app(FiscalDashboardApiController::class)->getDashboardStats($request)->getData(true)['data'];
        $this->assertEquals(100000, $stats['montant_attendu']);
        $this->assertEquals(10000, $stats['paiements_aujourdhui']);
        $this->assertSame(2, $stats['total_operateurs']);
    }

    public function test_agent_sans_affectation_ne_voit_rien(): void
    {
        [$sansAff] = $this->fieldAgent('ROLE_ENQUETEUR');
        $this->actingAs($sansAff);

        $stats = app(FiscalDashboardApiController::class)->getDashboardStats(Request::create('/x'))->getData(true)['data'];
        $this->assertEquals(0, $stats['montant_attendu']);
        $this->assertSame(0, $stats['total_operateurs']);
    }

    public function test_routes_toujours_refusees_a_un_agent_par_http(): void
    {
        foreach (['/api/v1/paiements', '/api/v1/recouvrements', '/api/v1/exonerations', '/api/v1/dashboard/taxes'] as $uri) {
            $this->actingAs($this->agentQ2, 'sanctum')->getJson($uri)->assertStatus(403);
        }
    }
}
