<?php

namespace Tests\Feature\Backend;

use App\Models\Operateur;
use App\Models\PaiementTaxe;
use App\Models\Taxe;
use App\Models\TaxeOperateur;
use App\Models\User;
use App\Services\TaxAssignmentService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Security\Concerns\CreatesSecurityActors;
use Tests\TestCase;

/**
 * BE-002 (P0) : un paiement mobile (/tax-payments, /tax-payments/sync) doit désigner une créance existante
 * exactement (contrat gelé §3.9-3.10, DEC-012) : `taxe_operateur_id`, ou `operateur_id` + `selected_tax_type_id`
 * (id exact de la taxe). Sinon 422 validation_failed (errors.taxe_operateur_id), en lot une erreur par paiement.
 * Jamais de recherche par libellé, de « première taxe active » ni de création d'affectation au paiement.
 */
class ExactAssessmentPaymentTest extends TestCase
{
    use CreatesSecurityActors;
    use RefreshDatabase;

    private Taxe $patente;

    private Taxe $odp;

    private Operateur $op;

    private Operateur $autreOp;

    private TaxeOperateur $creance;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.debug' => false]);
        Carbon::setTestNow(Carbon::create(2026, 12, 14, 10));

        // Taxe « ODP » active, la première du catalogue : c'était la cible du repli supprimé.
        $this->odp = Taxe::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'code' => 'ODP', 'nom' => 'TEST_Taxe ODP',
            'montant' => 15000, 'mode_calcul' => 'fixe', 'periodicite' => 'annuelle', 'actif' => true, 'ordre' => 0,
        ]);
        $this->patente = Taxe::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'code' => 'PAT-COMM', 'nom' => 'TEST_Patente',
            'montant' => 50000, 'mode_calcul' => 'fixe', 'periodicite' => 'annuelle', 'actif' => true, 'ordre' => 1,
        ]);
        $this->op = Operateur::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'nom_commercial' => 'TEST_Op_BE002',
            'effectif_total' => 1, 'statut' => 'valide',
        ]);
        $this->autreOp = Operateur::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'nom_commercial' => 'TEST_Op_BE002_autre',
            'effectif_total' => 1, 'statut' => 'valide',
        ]);
        // Seule créance de l'opérateur : la patente 2026.
        $this->creance = app(TaxAssignmentService::class)->assignTaxToOperateur($this->op, $this->patente, 2026);
        $this->admin = $this->makeUser('ROLE_ADMIN');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function paiement(array $champs): array
    {
        return array_merge(['uuid' => (string) Str::uuid(), 'montant' => 1000, 'mode_paiement' => 'Espèces'], $champs);
    }

    private function payer(array $body)
    {
        return $this->actingAs($this->admin, 'sanctum')->postJson('/api/v1/tax-payments', $body);
    }

    private function sync(array $payments)
    {
        return $this->actingAs($this->admin, 'sanctum')->postJson('/api/v1/tax-payments/sync', ['payments' => $payments]);
    }

    private function assertAucuneImputation(int $creancesAvant): void
    {
        $this->assertSame(0, PaiementTaxe::count());
        $this->assertSame($creancesAvant, TaxeOperateur::withTrashed()->count(), 'aucune créance créée au paiement');
        $this->assertSame(0.0, (float) $this->creance->fresh()->montant_paye);
    }

    private function assert422Creance($res): void
    {
        $res->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonStructure(['errors' => ['taxe_operateur_id']]);
    }

    public function test_paiement_sans_creance_ni_couple_422(): void
    {
        $avant = TaxeOperateur::withTrashed()->count();

        $this->assert422Creance($this->payer($this->paiement(['taxe_operateur_id' => null])));
        $this->assert422Creance($this->payer($this->paiement(['taxe_operateur_id' => 0, 'operateur_id' => $this->op->id])));

        $this->assertAucuneImputation($avant);
    }

    public function test_corps_mobile_reel_taxe_operateur_id_null_et_type_libelle_422_sans_creation(): void
    {
        // Forme du corps envoyé aujourd'hui par l'écran d'encaissement mobile (MOB-038) : id null + libellé.
        $avant = TaxeOperateur::withTrashed()->count();

        $this->assert422Creance($this->payer($this->paiement([
            'taxe_operateur_id' => null, 'operateur_id' => $this->op->uuid, 'selected_tax_type_id' => 'taxe_odp',
        ])));

        $this->assertAucuneImputation($avant);
        $this->assertSame(0, TaxeOperateur::where('taxe_id', $this->odp->id)->count());
    }

    public function test_libelle_ou_code_a_la_place_de_l_id_de_taxe_422(): void
    {
        $avant = TaxeOperateur::withTrashed()->count();

        foreach ([
            ['selected_tax_type_id' => 'TEST_Patente'],     // nom exact
            ['selected_tax_type_id' => 'patente'],          // ancien LIKE flou
            ['selected_tax_type_id' => 'PAT-COMM'],         // code
            ['taxe_code' => 'PAT-COMM'],                    // ancien champ de recherche
            ['taxe_nom' => 'TEST_Patente'],                 // ancien champ de recherche
        ] as $variante) {
            $this->assert422Creance($this->payer($this->paiement(['operateur_id' => $this->op->id] + $variante)));
        }

        $this->assertAucuneImputation($avant);
    }

    public function test_creance_d_un_autre_operateur_422(): void
    {
        $creanceAutre = app(TaxAssignmentService::class)->assignTaxToOperateur($this->autreOp, $this->patente, 2026);
        $avant = TaxeOperateur::withTrashed()->count();

        $this->assert422Creance($this->payer($this->paiement([
            'taxe_operateur_id' => $creanceAutre->id, 'operateur_id' => $this->op->id,
        ])));
        // Taxe existante au catalogue mais sans créance pour CET opérateur : aucune affectation implicite.
        $this->assert422Creance($this->payer($this->paiement([
            'operateur_id' => $this->op->id, 'selected_tax_type_id' => $this->odp->id,
        ])));

        $this->assertAucuneImputation($avant);
        $this->assertSame(0.0, (float) $creanceAutre->fresh()->montant_paye);
    }

    public function test_id_de_creance_introuvable_sans_repli_sur_le_couple(): void
    {
        $avant = TaxeOperateur::withTrashed()->count();

        // Le couple désignerait une créance valide, mais l'id transmis est faux : pas de repli.
        $this->assert422Creance($this->payer($this->paiement([
            'taxe_operateur_id' => (string) Str::uuid(),
            'operateur_id' => $this->op->id, 'selected_tax_type_id' => $this->patente->id,
        ])));

        $this->assertAucuneImputation($avant);
    }

    public function test_designation_exacte_acceptee_par_id_et_par_couple(): void
    {
        $this->payer($this->paiement(['taxe_operateur_id' => $this->creance->id, 'operateur_id' => $this->op->uuid]))
            ->assertCreated();
        $this->payer($this->paiement([
            'operateur_id' => $this->op->uuid, 'selected_tax_type_id' => $this->patente->id, 'periode_fiscale' => '2026',
        ]))->assertCreated();

        $this->assertSame(2, PaiementTaxe::where('taxe_operateur_id', $this->creance->id)->count());
        $this->assertSame(2000.0, (float) $this->creance->fresh()->montant_paye);
        $this->assertSame(1, TaxeOperateur::withTrashed()->where('operateur_id', $this->op->id)->count());
    }

    public function test_lot_mixte_un_resultat_par_paiement_sans_bloquer_les_autres(): void
    {
        $avant = TaxeOperateur::withTrashed()->count();
        $bon = $this->paiement(['taxe_operateur_id' => $this->creance->id]);
        $sansCreance = $this->paiement(['taxe_operateur_id' => null, 'operateur_id' => $this->op->id, 'selected_tax_type_id' => 'taxe_odp']);
        $bonCouple = $this->paiement(['operateur_id' => $this->op->id, 'selected_tax_type_id' => $this->patente->id]);
        $introuvable = $this->paiement(['taxe_operateur_id' => (string) Str::uuid()]);

        $res = $this->sync([$sansCreance, $bon, $introuvable, $bonCouple])->assertOk();

        $res->assertJsonCount(2, 'data.synced')
            ->assertJsonPath('data.synced.0.uuid', $bon['uuid'])
            ->assertJsonPath('data.synced.1.uuid', $bonCouple['uuid'])
            ->assertJsonCount(2, 'data.errors')
            ->assertJsonPath('data.errors.0.uuid', $sansCreance['uuid'])
            ->assertJsonPath('data.errors.0.code', 'validation_failed')
            ->assertJsonPath('data.errors.1.uuid', $introuvable['uuid'])
            ->assertJsonPath('data.errors.1.code', 'validation_failed');

        $this->assertSame(2, PaiementTaxe::count());
        $this->assertSame(2000.0, (float) $this->creance->fresh()->montant_paye);
        $this->assertSame($avant, TaxeOperateur::withTrashed()->count());
    }

    public function test_rejeu_idempotent_du_lot_toujours_accepte(): void
    {
        $p = $this->paiement(['operateur_id' => $this->op->id, 'selected_tax_type_id' => $this->patente->id]);

        $premier = $this->sync([$p])->assertOk();
        $second = $this->sync([$p])->assertOk();

        $this->assertSame([], $premier->json('data.errors'));
        $this->assertSame([], $second->json('data.errors'));
        $this->assertSame($premier->json('data.synced.0.numero_recu'), $second->json('data.synced.0.numero_recu'));
        $this->assertSame(1, PaiementTaxe::where('uuid', $p['uuid'])->count());
        $this->assertSame(1000.0, (float) $this->creance->fresh()->montant_paye);
    }
}
