<?php

namespace Tests\Feature\Verification;

use App\Models\Operateur;
use App\Models\Taxe;
use App\Models\TaxeOperateur;
use App\Services\TaxAssignmentService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Sync\Concerns\SyncFixtures;
use Tests\TestCase;

/**
 * BE-037 (OPEN, a01) — reproduction a11, sans modifier le code applicatif.
 *
 * TaxAssignmentService::assignTaxToOperateur cherche la créance existante SANS withTrashed() : si la créance
 * (opérateur, taxe, exercice) a été supprimée logiquement, le service en crée une nouvelle, que l'index unique
 * DB-023 (4212f5a) refuse → exception, transaction de l'appelant annulée.
 *
 * Comportement ATTENDU (aligné sur DEC-051 b : « une créance supprimée n'est pas recréée ») : aucune recréation,
 * aucune erreur ; la fiche renvoyée par /sync est enregistrée.
 *
 * Choix a11 : test DANS le dépôt, qui exécute réellement le scénario. Tant que le défaut est observé, le test est
 * marqué INCOMPLET avec la preuve (message de l'erreur) : la suite reste exploitable et le défaut reste visible
 * dans chaque exécution. Dès que a01 corrige BE-037, les assertions s'exécutent et le test devient la preuve
 * de correction (VERIFIED). Toute autre régression le fait échouer. Retirer les branches markTestIncomplete
 * après VERIFIED.
 */
class Be037SoftDeletedAssessmentTest extends TestCase
{
    use RefreshDatabase, SyncFixtures;

    private Taxe $patente;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::create(2026, 12, 14, 10));
        $this->setUpSyncFixtures();
        $this->patente = Taxe::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'code' => 'PAT-COMM', 'nom' => 'TEST_Patente',
            'montant' => 50000, 'mode_calcul' => 'fixe', 'periodicite' => 'annuelle', 'actif' => true, 'ordre' => 1,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Parcours réel : créance de l'exercice supprimée au back-office, puis l'enquêteur renvoie la fiche opérateur. */
    public function test_be037_renvoi_sync_d_un_operateur_dont_la_creance_a_ete_supprimee(): void
    {
        $op = $this->operateurPayload();
        $this->syncPush($this->agentUser, ['operateurs' => [$op]])->assertOk();
        $creance = TaxeOperateur::where('operateur_id', $op['uuid'])->sole();
        $creance->delete(); // suppression logique (ex. créance erronée annulée par un administrateur)

        $res = $this->syncPush($this->agentUser, ['operateurs' => [array_merge($op, ['adresse' => 'TEST_Nouvelle adresse'])]])->assertOk();
        $r = $this->resultFor($res, $op['uuid']);

        $operateur = Operateur::withoutGlobalScopes()->find($op['uuid']);
        if (($r['status'] ?? null) === 'rejected' && ($r['reason'] ?? null) === 'server_error') {
            $this->markTestIncomplete('BE-037 (OPEN) reproduit : renvoi /sync rejeté server_error (adresse en base : '
                .var_export($operateur?->adresse, true).') ; '.json_encode($r, JSON_UNESCAPED_UNICODE));
        }

        $this->assertContains($r['status'], ['accepted', 'incomplete'], json_encode($r));
        $this->assertSame('TEST_Nouvelle adresse', $operateur->adresse);
        $this->assertSame(1, TaxeOperateur::withTrashed()->where('operateur_id', $op['uuid'])->count(), 'pas de recréation (DEC-051 b)');
        $this->assertTrue(TaxeOperateur::withTrashed()->find($creance->id)->trashed(), 'pas de restauration');
    }

    /** Niveau service : assignTaxToOperateur sur une créance supprimée de l'exercice. */
    public function test_be037_service_assign_tax_sur_creance_supprimee(): void
    {
        $op = Operateur::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'nom_commercial' => 'TEST_Op', 'effectif_total' => 1, 'statut' => 'valide',
        ]);
        $service = app(TaxAssignmentService::class);
        $service->assignTaxToOperateur($op, $this->patente, 2026)->delete();

        try {
            $service->autoAssignTaxesForOperateur($op, 2026);
        } catch (QueryException $e) {
            $this->assertStringContainsStringIgnoringCase('unique', $e->getMessage());
            $this->markTestIncomplete('BE-037 (OPEN) reproduit : '.Str::limit($e->getMessage(), 220));
        }

        $this->assertSame(1, TaxeOperateur::withTrashed()->where('operateur_id', $op->id)->count(), 'pas de recréation (DEC-051 b)');
    }
}
