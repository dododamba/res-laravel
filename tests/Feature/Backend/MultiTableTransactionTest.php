<?php

namespace Tests\Feature\Backend;

use App\Enums\TaxeStatut;
use App\Models\Exoneration;
use App\Models\HistoriqueMaison;
use App\Models\Maison;
use App\Models\Operateur;
use App\Models\Parameters\Carre;
use App\Models\Parameters\CategorieOperateur;
use App\Models\Parameters\Quartier;
use App\Models\Taxe;
use App\Models\TaxeOperateur;
use App\Services\TaxAssignmentService;
use App\Services\TaxCalculationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\Security\Concerns\CreatesSecurityActors;
use Tests\TestCase;

/**
 * BE-018 : opérations multi-tables atomiques — un échec de la 2e écriture annule la 1re
 * (opérateur + taxes, habitat + historique, exonération + recalcul de la créance).
 */
class MultiTableTransactionTest extends TestCase
{
    use CreatesSecurityActors;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.debug' => false]);
    }

    private function taxeOperateur(): TaxeOperateur
    {
        $op = Operateur::create(['id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'nom_commercial' => 'TEST_Op_Tx']);
        $taxe = Taxe::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'code' => 'TEST-TX', 'nom' => 'TEST_Taxe',
            'montant' => 1000, 'mode_calcul' => 'fixe', 'periodicite' => 'annuelle', 'actif' => true,
        ]);

        return TaxeOperateur::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'operateur_id' => $op->id, 'taxe_id' => $taxe->id,
            'annee_fiscale' => (int) now()->year, 'montant_attendu' => 1000, 'montant_paye' => 0, 'reste_a_payer' => 1000,
            'date_limite' => now()->endOfYear(), 'statut' => TaxeStatut::A_PAYER,
        ]);
    }

    private function recalculEnEchec(): void
    {
        $this->mock(TaxCalculationService::class, function ($mock) {
            $mock->shouldReceive('updateTaxeOperateurStatus')->andThrow(new RuntimeException('TEST_panne_recalcul'));
        });
    }

    public function test_operateur_api_annule_si_l_affectation_des_taxes_echoue(): void
    {
        $this->mock(TaxAssignmentService::class, function ($mock) {
            $mock->shouldReceive('autoAssignTaxesForOperateur')->andThrow(new RuntimeException('TEST_panne_taxes'));
        });
        $categorie = CategorieOperateur::create(['nom' => 'TEST_Cat_Tx', 'code' => 'TEST-CTX']);
        $admin = $this->makeUser('ROLE_ADMIN');
        $uuid = (string) Str::uuid();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/operateurs', ['uuid' => $uuid, 'nomCommercial' => 'TEST_Op_Atomique', 'categorie_id' => $categorie->id])
            ->assertStatus(500);

        $this->assertNull(Operateur::withTrashed()->find($uuid), 'pas d\'opérateur sans ses taxes');
    }

    public function test_exoneration_api_annulee_si_le_recalcul_echoue(): void
    {
        $taxeOp = $this->taxeOperateur();
        $this->recalculEnEchec();
        $admin = $this->makeUser('ROLE_ADMIN');

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/exonerations', [
            'taxe_operateur_id' => $taxeOp->id, 'motif' => 'TEST_motif', 'autorite' => 'TEST_autorite', 'montant_exonere' => 500,
        ])->assertStatus(500);

        $this->assertSame(0, Exoneration::count(), 'pas d\'exonération sans recalcul du solde');
    }

    public function test_exoneration_web_annulee_si_le_recalcul_echoue(): void
    {
        $taxeOp = $this->taxeOperateur();
        $this->recalculEnEchec();
        $this->withoutExceptionHandling();
        $admin = $this->makeUser('ROLE_SUPER_ADMIN');

        try {
            $this->actingAs($admin)->post(route('exonerations.store'), [
                'taxe_operateur_id' => $taxeOp->id, 'motif' => 'TEST_motif', 'autorite' => 'TEST_autorite',
                'date_exoneration' => now()->toDateString(), 'montant_exonere' => 500,
            ]);
            $this->fail('exception attendue');
        } catch (RuntimeException $e) {
            $this->assertSame('TEST_panne_recalcul', $e->getMessage());
        }

        $this->assertSame(0, Exoneration::count());
    }

    public function test_habitat_web_annule_si_l_historique_echoue(): void
    {
        $q = Quartier::create(['id' => (string) Str::uuid(), 'nom' => 'TEST_Q_Tx', 'code' => 'TEST-QTX']);
        $carre = Carre::create(['id' => (string) Str::uuid(), 'quartier_id' => $q->id, 'nom' => 'TEST_C_Tx', 'code' => 'TEST-CTX2', 'slug' => 'test-ctx2']);
        HistoriqueMaison::creating(fn () => throw new RuntimeException('TEST_panne_historique'));
        $this->withoutExceptionHandling();
        $admin = $this->makeUser('ROLE_SUPER_ADMIN');

        try {
            $this->actingAs($admin)->post(route('maison.store'), [
                'numero_porte' => 77, 'adresse' => 'TEST_Rue Tx', 'carre_id' => $carre->id,
                'nombre_hommes' => 1, 'nombre_femmes' => 1, 'nombre_enfants' => 0,
            ]);
            $this->fail('exception attendue');
        } catch (RuntimeException $e) {
            $this->assertSame('TEST_panne_historique', $e->getMessage());
        }

        $this->assertSame(0, Maison::withTrashed()->where('adresse', 'TEST_Rue Tx')->count(), 'pas de fiche sans historique');
    }
}
