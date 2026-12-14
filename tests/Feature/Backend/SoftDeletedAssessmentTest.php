<?php

namespace Tests\Feature\Backend;

use App\Enums\TaxeStatut;
use App\Models\Operateur;
use App\Models\PaiementTaxe;
use App\Models\Taxe;
use App\Models\TaxeOperateur;
use App\Services\AnnualTaxAssessmentService;
use App\Services\TaxAssignmentService;
use App\Services\TaxCalculationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Security\Concerns\CreatesSecurityActors;
use Tests\TestCase;

/**
 * BE-037 / DEC-051 b : une créance (opérateur, taxe, exercice) supprimée logiquement n'est ni recréée ni
 * restaurée, par aucun chemin (auto-affectation, encaissement) ; l'encaissement qui la vise est refusé en 422
 * (errors.taxe_operateur_id), jamais en 500. Une création concurrente refusée par l'index unique DB-023 est
 * absorbée (créance existante renvoyée / comptée « déjà présente »).
 */
class SoftDeletedAssessmentTest extends TestCase
{
    use CreatesSecurityActors;
    use RefreshDatabase;

    private Taxe $patente;

    private Operateur $op;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.debug' => false]);
        Carbon::setTestNow(Carbon::create(2026, 12, 14, 10));

        $this->patente = Taxe::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'code' => 'PAT-COMM', 'nom' => 'TEST_Patente',
            'montant' => 50000, 'mode_calcul' => 'fixe', 'periodicite' => 'annuelle', 'actif' => true, 'ordre' => 1,
        ]);
        $this->op = Operateur::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'nom_commercial' => 'TEST_Op_BE037',
            'effectif_total' => 1, 'statut' => 'valide',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function service(): TaxAssignmentService
    {
        return app(TaxAssignmentService::class);
    }

    private function creanceSupprimee(): TaxeOperateur
    {
        $creance = $this->service()->assignTaxToOperateur($this->op, $this->patente, 2026);
        $creance->delete();

        return $creance;
    }

    private function insertBrut(int $annee = 2026): string
    {
        $id = (string) Str::uuid();
        DB::table('taxe_operateurs')->insert([
            'id' => $id, 'uuid' => $id, 'operateur_id' => $this->op->id, 'taxe_id' => $this->patente->id,
            'annee_fiscale' => $annee, 'montant_attendu' => 50000, 'montant_paye' => 0, 'reste_a_payer' => 50000,
            'date_limite' => '2026-12-31', 'statut' => TaxeStatut::A_PAYER->value, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    public function test_assign_sur_creance_supprimee_renvoie_null_sans_recreer_ni_restaurer(): void
    {
        $creance = $this->creanceSupprimee();

        $this->assertNull($this->service()->assignTaxToOperateur($this->op, $this->patente, 2026));
        $this->assertSame([], $this->service()->autoAssignTaxesForOperateur($this->op, 2026));

        $this->assertSame(1, TaxeOperateur::withTrashed()->where('operateur_id', $this->op->id)->count());
        $this->assertTrue(TaxeOperateur::withTrashed()->find($creance->id)->trashed());
    }

    public function test_autre_exercice_non_concerne_par_la_suppression(): void
    {
        $this->creanceSupprimee();

        $creance2027 = $this->service()->assignTaxToOperateur($this->op, $this->patente, 2027);

        $this->assertNotNull($creance2027);
        $this->assertSame(2027, $creance2027->annee_fiscale);
        $this->assertSame(2, TaxeOperateur::withTrashed()->where('operateur_id', $this->op->id)->count());
    }

    public function test_encaissement_mobile_par_operateur_et_taxe_sur_creance_supprimee_422(): void
    {
        $this->creanceSupprimee();
        $admin = $this->makeUser('ROLE_ADMIN');

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/tax-payments', [
            'uuid' => (string) Str::uuid(), 'operateur_id' => $this->op->id, 'selected_tax_type_id' => $this->patente->id,
            'montant' => 1000, 'mode_paiement' => 'Espèces', 'periode_fiscale' => '2026',
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonPath('errors.taxe_operateur_id.0', 'La créance de cette taxe pour l\'exercice 2026 a été supprimée : aucun encaissement n\'est possible.');

        $this->assertSame(0, PaiementTaxe::count());
        $this->assertSame(1, TaxeOperateur::withTrashed()->where('operateur_id', $this->op->id)->count());
    }

    public function test_encaissement_mobile_par_id_de_creance_supprimee_422(): void
    {
        $creance = $this->creanceSupprimee();
        $admin = $this->makeUser('ROLE_ADMIN');

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/tax-payments', [
            'uuid' => (string) Str::uuid(), 'taxe_operateur_id' => $creance->id, 'montant' => 1000, 'mode_paiement' => 'Espèces',
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonStructure(['errors' => ['taxe_operateur_id']]);

        $this->assertSame(0, PaiementTaxe::count());
    }

    public function test_lot_de_paiements_hors_ligne_creance_supprimee_en_erreur_validation_les_autres_passent(): void
    {
        $this->creanceSupprimee();
        $autreTaxe = Taxe::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'code' => 'TAX-SALU', 'nom' => 'TEST_Salubrite',
            'montant' => 10000, 'mode_calcul' => 'fixe', 'periodicite' => 'annuelle', 'actif' => true, 'ordre' => 2,
        ]);
        $bonne = $this->service()->assignTaxToOperateur($this->op, $autreTaxe, 2026);
        $admin = $this->makeUser('ROLE_ADMIN');

        $mauvais = ['uuid' => (string) Str::uuid(), 'operateur_id' => $this->op->id, 'selected_tax_type_id' => $this->patente->id,
            'montant' => 1000, 'mode_paiement' => 'Espèces', 'periode_fiscale' => '2026'];
        $bon = ['uuid' => (string) Str::uuid(), 'taxe_operateur_id' => $bonne->id, 'montant' => 1000, 'mode_paiement' => 'Espèces'];

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/tax-payments/sync', ['payments' => [$mauvais, $bon]])
            ->assertOk()
            ->assertJsonPath('data.synced.0.uuid', $bon['uuid'])
            ->assertJsonPath('data.errors.0.uuid', $mauvais['uuid'])
            ->assertJsonPath('data.errors.0.code', 'validation_failed');

        $this->assertSame(1, PaiementTaxe::count());
    }

    public function test_encaissement_back_office_sur_creance_supprimee_refuse_avec_message(): void
    {
        $creance = $this->creanceSupprimee();
        $superAdmin = $this->makeUser('ROLE_SUPER_ADMIN');

        $this->actingAs($superAdmin)->from('/fiscalite/paiements/create')
            ->post(route('paiements.store'), [
                'taxe_operateur_id' => $creance->id, 'montant' => 1000, 'mode_paiement' => 'Espèces',
                'date_paiement' => now()->toDateString(),
            ])
            ->assertRedirect('/fiscalite/paiements/create')
            ->assertSessionHasErrors(['taxe_operateur_id' => 'Cette créance est introuvable ou a été supprimée : aucun encaissement n\'est possible.']);

        $this->assertSame(0, PaiementTaxe::count());
    }

    public function test_create_if_absent_sur_doublon_renvoie_null_sans_annuler_la_transaction_appelante(): void
    {
        $existant = $this->insertBrut();

        DB::transaction(function () {
            $this->assertNull($this->service()->createAssessmentIfAbsent($this->op, $this->patente, 2026));
            // La transaction de l'appelant reste utilisable après le refus de l'index (point de sauvegarde).
            $this->op->update(['nom_commercial' => 'TEST_Op_BE037_suite']);
        });

        $this->assertSame('TEST_Op_BE037_suite', $this->op->fresh()->nom_commercial);
        $this->assertSame([$existant], TaxeOperateur::withTrashed()->where('operateur_id', $this->op->id)->pluck('id')->all());
    }

    public function test_assign_course_concurrente_renvoie_la_creance_creee_par_l_autre_traitement(): void
    {
        $existant = $this->insertBrut(); // créée par un autre traitement après la lecture (simulée ci-dessous)

        $service = new class(app(TaxCalculationService::class)) extends TaxAssignmentService
        {
            private int $lectures = 0;

            public function findAssessment(Operateur $operateur, Taxe $taxe, int $anneeFiscale): ?TaxeOperateur
            {
                return $this->lectures++ === 0 ? null : parent::findAssessment($operateur, $taxe, $anneeFiscale);
            }
        };

        $resultat = $service->assignTaxToOperateur($this->op, $this->patente, 2026);

        $this->assertSame($existant, $resultat?->id);
        $this->assertSame(1, TaxeOperateur::withTrashed()->where('operateur_id', $this->op->id)->count());
    }

    public function test_creation_annuelle_course_concurrente_comptee_deja_presente(): void
    {
        $test = $this;
        $service = new class(app(TaxCalculationService::class), fn () => $test->insertBrut()) extends TaxAssignmentService
        {
            private bool $fait = false;

            public function __construct(TaxCalculationService $calc, private readonly \Closure $concurrent)
            {
                parent::__construct($calc);
            }

            public function isTaxApplicableToOperateur(Taxe $taxe, Operateur $operateur): bool
            {
                if (! $this->fait) { // créance insérée par un autre chemin après la photo des créances existantes
                    $this->fait = true;
                    ($this->concurrent)();
                }

                return parent::isTaxApplicableToOperateur($taxe, $operateur);
            }
        };
        $this->app->instance(TaxAssignmentService::class, $service);

        $resume = app(AnnualTaxAssessmentService::class)->createMissingAssessments(2026);

        $this->assertSame(0, $resume['creees']);
        $this->assertSame(1, $resume['deja_presentes']);
        $this->assertSame(1, TaxeOperateur::withTrashed()->where('operateur_id', $this->op->id)->count());
    }
}
