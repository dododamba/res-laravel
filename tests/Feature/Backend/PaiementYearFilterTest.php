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
 * BE-028 : filtre par année des paiements en intervalle de dates (et non whereYear()).
 */
class PaiementYearFilterTest extends TestCase
{
    use CreatesSecurityActors;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $op = Operateur::create(['id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'nom_commercial' => 'TEST_Op']);
        $taxe = Taxe::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'code' => 'TEST-T', 'nom' => 'TEST_Taxe',
            'montant' => 1000, 'mode_calcul' => 'fixe', 'periodicite' => 'annuelle', 'actif' => true,
        ]);
        $taxeOp = TaxeOperateur::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'operateur_id' => $op->id, 'taxe_id' => $taxe->id,
            'annee_fiscale' => 2026, 'montant_attendu' => 1000, 'montant_paye' => 0, 'reste_a_payer' => 1000,
            'date_limite' => '2026-12-31', 'statut' => TaxeStatut::A_PAYER,
        ]);

        // Bornes : seuls les deux paiements de 2026 doivent sortir.
        foreach (['2025-12-31 23:59:59', '2026-01-01 00:00:00', '2026-12-31 23:59:59', '2027-01-01 00:00:00'] as $date) {
            PaiementTaxe::create(['taxe_operateur_id' => $taxeOp->id, 'date_paiement' => $date, 'montant' => 10, 'mode_paiement' => 'Espèces']);
        }
    }

    public function test_scope_retient_exactement_l_annee_civile_sans_fonction_sur_la_colonne(): void
    {
        $query = PaiementTaxe::query()->payesEnAnnee('2026');
        $this->assertSame(2, $query->count());
        $this->assertStringNotContainsStringIgnoringCase('strftime', $query->toSql());
        $this->assertStringNotContainsStringIgnoringCase('year(', $query->toSql());

        $this->assertSame(0, PaiementTaxe::query()->payesEnAnnee('abc')->count());
    }

    public function test_liste_web_et_api_filtrees_par_annee(): void
    {
        $admin = $this->makeUser('ROLE_SUPER_ADMIN');

        $this->actingAs($admin)->get('/paiements?annee=2026')->assertOk()
            ->assertViewHas('paiements', fn ($p) => $p->total() === 2);

        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/paiements?annee=2026')->assertOk()
            ->assertJsonPath('data.total', 2);
    }
}
