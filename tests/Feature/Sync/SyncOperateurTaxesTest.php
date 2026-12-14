<?php

namespace Tests\Feature\Sync;

use App\Models\Operateur;
use App\Models\Taxe;
use App\Models\TaxeOperateur;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Sync\Concerns\SyncFixtures;
use Tests\TestCase;

/**
 * BE-034 — un opérateur reçu par /sync reçoit ses créances fiscales dès son enregistrement
 * (plus seulement à la première consultation GET /operators/{id}/taxes).
 */
class SyncOperateurTaxesTest extends TestCase
{
    use RefreshDatabase, SyncFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSyncFixtures();
        Taxe::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'code' => 'PAT-COMM', 'nom' => 'TEST_Patente',
            'montant' => 50000, 'mode_calcul' => 'fixe', 'periodicite' => 'annuelle', 'actif' => true, 'ordre' => 1,
        ]);
    }

    public function test_operateur_synchronise_a_ses_creances_sans_doublon_au_renvoi(): void
    {
        $op = $this->operateurPayload();

        $this->syncPush($this->agentUser, ['operateurs' => [$op]])->assertOk();
        $creances = TaxeOperateur::where('operateur_id', $op['uuid'])->get();
        $this->assertCount(1, $creances);
        $this->assertSame((int) now()->year, (int) $creances->first()->annee_fiscale);

        // Renvoi modifié : pas de seconde créance.
        $this->syncPush($this->agentUser, ['operateurs' => [array_merge($op, ['adresse' => 'TEST_Modif'])]])->assertOk();
        $this->assertSame(1, TaxeOperateur::where('operateur_id', $op['uuid'])->count());
        $this->assertSame(2, Operateur::withoutGlobalScopes()->find($op['uuid'])->version);
    }

    public function test_operateur_refuse_aucune_creance(): void
    {
        $op = $this->operateurPayload(['carreId' => null]);

        $r = $this->resultFor($this->syncPush($this->agentUser, ['operateurs' => [$op]])->assertOk(), $op['uuid']);
        $this->assertSame('rejected', $r['status']);
        $this->assertSame(0, TaxeOperateur::count());
    }

    public function test_echec_d_affectation_annule_la_fiche(): void
    {
        TaxeOperateur::creating(function () {
            throw new \RuntimeException('TEST panne affectation');
        });
        $op = $this->operateurPayload();

        $r = $this->resultFor($this->syncPush($this->agentUser, ['operateurs' => [$op]])->assertOk(), $op['uuid']);
        $this->assertSame(['rejected', 'server_error'], [$r['status'], $r['reason']]);
        $this->assertNull(Operateur::withoutGlobalScopes()->find($op['uuid']));
    }
}
