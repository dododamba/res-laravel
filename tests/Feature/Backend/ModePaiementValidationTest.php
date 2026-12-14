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
 * BE-009 : mode_paiement contrôlé contre l'énumération ModePaiement → 422 (avant : ValueError → 500).
 */
class ModePaiementValidationTest extends TestCase
{
    use CreatesSecurityActors;
    use RefreshDatabase;

    private TaxeOperateur $taxeOp;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.debug' => false]);

        $op = Operateur::create(['id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'nom_commercial' => 'TEST_Op_Mode']);
        $taxe = Taxe::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'code' => 'TEST-MODE', 'nom' => 'TEST_Taxe',
            'montant' => 1000, 'mode_calcul' => 'fixe', 'periodicite' => 'annuelle', 'actif' => true,
        ]);
        $this->taxeOp = TaxeOperateur::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'operateur_id' => $op->id, 'taxe_id' => $taxe->id,
            'annee_fiscale' => (int) now()->year, 'montant_attendu' => 1000, 'montant_paye' => 0, 'reste_a_payer' => 1000,
            'date_limite' => now()->endOfYear(), 'statut' => TaxeStatut::A_PAYER,
        ]);
    }

    private function paiement(string $mode): array
    {
        return ['uuid' => (string) Str::uuid(), 'taxe_operateur_id' => $this->taxeOp->id, 'montant' => 100, 'mode_paiement' => $mode];
    }

    public function test_tax_payments_mode_inconnu_422(): void
    {
        $admin = $this->makeUser('ROLE_ADMIN');

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/tax-payments', $this->paiement('Bitcoin'))
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonStructure(['errors' => ['mode_paiement']]);
        $this->assertSame(0, PaiementTaxe::count());
    }

    public function test_lot_mode_inconnu_rejete_par_paiement_les_autres_passent(): void
    {
        $admin = $this->makeUser('ROLE_ADMIN');
        $bon = $this->paiement('Mobile Money');
        $mauvais = $this->paiement('carte');

        $r = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/tax-payments/sync', ['payments' => [$mauvais, $bon]]);

        $r->assertOk()
            ->assertJsonPath('data.synced.0.uuid', $bon['uuid'])
            ->assertJsonPath('data.errors.0.uuid', $mauvais['uuid'])
            ->assertJsonPath('data.errors.0.code', 'validation_failed');
        $this->assertSame(1, PaiementTaxe::count());
    }

    public function test_paiements_legacy_et_web_mode_inconnu_refuse(): void
    {
        $admin = $this->makeUser('ROLE_ADMIN');

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/paiements', $this->paiement('Troc'))
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['mode_paiement']]);

        $this->resetAuth();
        $superAdmin = $this->makeUser('ROLE_SUPER_ADMIN');
        $this->actingAs($superAdmin)->from('/fiscalite/paiements/create')
            ->post(route('paiements.store'), $this->paiement('Troc') + ['date_paiement' => now()->toDateString()])
            ->assertSessionHasErrors('mode_paiement');

        $this->assertSame(0, PaiementTaxe::count());
    }
}
