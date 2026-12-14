<?php

namespace Tests\Feature\Backend;

use App\Enums\TaxeStatut;
use App\Models\Operateur;
use App\Models\Taxe;
use App\Models\TaxeOperateur;
use App\Services\TaxAssignmentService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Security\Concerns\CreatesSecurityActors;
use Tests\TestCase;

/**
 * BE-019 (partiel) / DEC-032 : exercice fiscal = année civile (plus de 2026 en dur), pas de recalcul
 * rétroactif du montant d'un exercice passé, GET situation fiscale sans écriture des statuts.
 */
class FiscalYearTest extends TestCase
{
    use CreatesSecurityActors;
    use RefreshDatabase;

    private Operateur $operateur;

    private Taxe $taxe;

    protected function setUp(): void
    {
        parent::setUp();
        $this->operateur = Operateur::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'nom_commercial' => 'TEST_Op_Fiscal', 'effectif_total' => 2,
        ]);
        $this->taxe = Taxe::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'code' => 'PAT-COMM', 'nom' => 'TEST_Patente',
            'montant' => 50000, 'mode_calcul' => 'fixe', 'periodicite' => 'annuelle', 'actif' => true, 'ordre' => 1,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function creance(int $annee, array $extra = []): TaxeOperateur
    {
        return TaxeOperateur::create(array_merge([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'operateur_id' => $this->operateur->id,
            'taxe_id' => $this->taxe->id, 'annee_fiscale' => $annee, 'montant_attendu' => 50000, 'montant_paye' => 0,
            'reste_a_payer' => 50000, 'date_limite' => Carbon::create($annee, 12, 31), 'statut' => TaxeStatut::A_PAYER,
        ], $extra));
    }

    public function test_affectation_automatique_sur_l_annee_civile_en_cours(): void
    {
        Carbon::setTestNow(Carbon::create(2027, 1, 2, 9));

        app(TaxAssignmentService::class)->autoAssignTaxesForOperateur($this->operateur);

        $creance = TaxeOperateur::where('operateur_id', $this->operateur->id)->firstOrFail();
        $this->assertSame(2027, $creance->annee_fiscale);
        $this->assertSame('2027-12-31', $creance->date_limite->toDateString());
    }

    public function test_exercice_passe_non_recalcule_exercice_en_cours_recalcule(): void
    {
        Carbon::setTestNow(Carbon::create(2027, 3, 1, 9));
        $passe = $this->creance(2026);
        $courant = $this->creance(2027);
        $this->taxe->update(['montant' => 80000]); // nouveau tarif

        $service = app(TaxAssignmentService::class);
        $service->assignTaxToOperateur($this->operateur, $this->taxe->fresh(), 2026);
        $service->assignTaxToOperateur($this->operateur, $this->taxe->fresh(), 2027);

        $this->assertSame(50000.0, $passe->fresh()->montant_attendu, 'exercice 2026 : montant de l\'époque conservé');
        $this->assertSame(TaxeStatut::EN_RETARD, $passe->fresh()->statut, 'le statut reste tenu à jour');
        $this->assertSame(80000.0, $courant->fresh()->montant_attendu, 'exercice en cours : comportement inchangé');
    }

    public function test_get_situation_fiscale_n_enregistre_pas_les_statuts(): void
    {
        Carbon::setTestNow(Carbon::create(2027, 2, 1, 9));
        $creance = $this->creance(2026); // échéance 31/12/2026 dépassée, statut stocké « A payer »
        DB::table('taxe_operateurs')->where('id', $creance->id)->update(['updated_at' => '2026-06-01 00:00:00']);
        $admin = $this->makeUser('ROLE_ADMIN');

        $response = $this->actingAs($admin, 'sanctum')->getJson("/api/v1/operators/{$this->operateur->id}/taxes");

        $response->assertOk()
            ->assertJsonPath('data.taxes.0.statut', TaxeStatut::EN_RETARD->value)
            ->assertJsonPath('data.operateur.total_du', 50000)
            ->assertJsonPath('data.operateur.reste_a_payer', 50000);
        $row = DB::table('taxe_operateurs')->where('id', $creance->id)->first();
        $this->assertSame(TaxeStatut::A_PAYER->value, $row->statut, 'aucune écriture en GET');
        $this->assertSame('2026-06-01 00:00:00', $row->updated_at);
        $this->assertSame(1, TaxeOperateur::count());
    }
}
