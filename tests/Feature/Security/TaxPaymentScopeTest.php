<?php

namespace Tests\Feature\Security;

use App\Enums\TaxeStatut;
use App\Models\Operateur;
use App\Models\PaiementTaxe;
use App\Models\Parameters\Carre;
use App\Models\Parameters\Quartier;
use App\Models\Taxe;
use App\Models\TaxeOperateur;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Security\Concerns\CreatesFieldAgents;
use Tests\TestCase;

/**
 * SEC-005 — encaissements mobiles : zone de l'encaisseur contrôlée (lot hors ligne et paiement
 * connecté) et paiement rattaché à l'agent du JETON, jamais à celui transmis par le client.
 */
class TaxPaymentScopeTest extends TestCase
{
    use CreatesFieldAgents, RefreshDatabase;

    private Quartier $q1;

    private Quartier $q2;

    private Carre $c1;

    private Carre $c1bis;

    private User $userA;

    private User $userB;

    private Taxe $taxe;

    protected function setUp(): void
    {
        parent::setUp();

        $this->q1 = $this->quartier('Q1');
        $this->q2 = $this->quartier('Q2');
        $this->c1 = $this->carre($this->q1, 'C1');
        $this->c1bis = $this->carre($this->q1, 'C1bis');

        [$this->userA] = $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $this->q1, 'carre' => $this->c1]]);
        [$this->userB] = $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $this->q2]]);

        $this->taxe = Taxe::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'code' => 'TEST_PATENTE', 'nom' => 'TEST_Patente',
            'montant' => 100000, 'mode_calcul' => 'fixe', 'periodicite' => 'annuelle', 'actif' => true,
        ]);
    }

    private function operateurAvecTaxe(Quartier $q, ?Carre $c): array
    {
        $op = Operateur::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'nom_commercial' => 'TEST_Op '.Str::random(5),
            'nom_entreprise' => 'TEST_SARL', 'quartier_id' => $q->id, 'carre_id' => $c?->id, 'effectif_total' => 1,
        ]);
        $taxeOp = TaxeOperateur::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'operateur_id' => $op->id, 'taxe_id' => $this->taxe->id,
            'annee_fiscale' => (int) date('Y'), 'montant_attendu' => 100000, 'montant_paye' => 0, 'reste_a_payer' => 100000,
            'date_limite' => now()->addDays(30), 'statut' => TaxeStatut::A_PAYER,
        ]);

        return [$op, $taxeOp];
    }

    private function paiement(TaxeOperateur $taxeOp, array $extra = []): array
    {
        return array_merge(['uuid' => (string) Str::uuid(), 'taxe_operateur_id' => $taxeOp->id, 'montant' => 1000, 'mode_paiement' => 'Espèces'], $extra);
    }

    private function sync(User $user, array $payments)
    {
        $this->resetAuth();

        return $this->actingAs($user, 'sanctum')->postJson('/api/v1/tax-payments/sync', ['payments' => $payments]);
    }

    public function test_lot_rattache_a_l_agent_du_jeton_et_ignore_agent_id_client(): void
    {
        [, $taxeOp] = $this->operateurAvecTaxe($this->q1, $this->c1);
        $p = $this->paiement($taxeOp, ['agent_id' => $this->userB->agent->id]);

        $this->sync($this->userA, [$p])->assertOk()->assertJsonCount(1, 'data.synced')->assertJsonCount(0, 'data.errors');

        $paiement = PaiementTaxe::where('uuid', $p['uuid'])->first();
        $this->assertSame($this->userA->agent->id, $paiement->agent_id);
        $this->assertSame($this->userA->id, $paiement->user_id);
    }

    public function test_lot_hors_zone_refuse_avec_code_forbidden(): void
    {
        [, $horsQuartier] = $this->operateurAvecTaxe($this->q2, null);
        [, $autreCarre] = $this->operateurAvecTaxe($this->q1, $this->c1bis);
        [, $ok] = $this->operateurAvecTaxe($this->q1, $this->c1);

        $p1 = $this->paiement($horsQuartier);
        $p2 = $this->paiement($autreCarre);
        $p3 = $this->paiement($ok);

        $res = $this->sync($this->userA, [$p1, $p2, $p3])->assertOk();
        $res->assertJsonCount(1, 'data.synced')->assertJsonPath('data.synced.0.uuid', $p3['uuid']);
        $res->assertJsonCount(2, 'data.errors')
            ->assertJsonPath('data.errors.0.uuid', $p1['uuid'])
            ->assertJsonPath('data.errors.0.code', 'forbidden')
            ->assertJsonPath('data.errors.1.code', 'forbidden');
        $this->assertSame(0, PaiementTaxe::whereIn('uuid', [$p1['uuid'], $p2['uuid']])->count());
        $this->assertSame(0.0, (float) $horsQuartier->fresh()->montant_paye);
    }

    public function test_hors_zone_par_operateur_id_ne_cree_aucune_taxe_affectee(): void
    {
        [$op] = $this->operateurAvecTaxe($this->q2, null);
        $autre = Taxe::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'code' => 'TEST_ODP', 'nom' => 'TEST_ODP',
            'montant' => 5000, 'mode_calcul' => 'fixe', 'periodicite' => 'annuelle', 'actif' => true,
        ]);
        $p = ['uuid' => (string) Str::uuid(), 'operateur_id' => $op->id, 'selected_tax_type_id' => $autre->id, 'montant' => 5000, 'mode_paiement' => 'Espèces'];

        $this->sync($this->userA, [$p])->assertOk()->assertJsonPath('data.errors.0.code', 'forbidden');
        $this->assertSame(0, TaxeOperateur::where('operateur_id', $op->id)->where('taxe_id', $autre->id)->count());
    }

    public function test_affectation_au_quartier_couvre_un_operateur_sans_carre(): void
    {
        [, $taxeOp] = $this->operateurAvecTaxe($this->q2, null);

        $this->sync($this->userB, [$this->paiement($taxeOp)])->assertOk()->assertJsonCount(1, 'data.synced');
    }

    public function test_paiement_connecte_hors_zone_403_forbidden(): void
    {
        [, $taxeOp] = $this->operateurAvecTaxe($this->q2, null);

        $this->actingAs($this->userA, 'sanctum')->postJson('/api/v1/tax-payments', $this->paiement($taxeOp))
            ->assertStatus(403)
            ->assertJsonPath('code', 'forbidden')
            ->assertJsonPath('success', false);
        $this->assertSame(0, PaiementTaxe::count());
    }

    public function test_paiement_connecte_dans_la_zone_rattache_au_jeton(): void
    {
        [, $taxeOp] = $this->operateurAvecTaxe($this->q1, $this->c1);
        $p = $this->paiement($taxeOp, ['agent_id' => $this->userB->agent->id]);

        $this->actingAs($this->userA, 'sanctum')->postJson('/api/v1/tax-payments', $p)->assertStatus(201);
        $this->assertSame($this->userA->agent->id, PaiementTaxe::where('uuid', $p['uuid'])->value('agent_id'));
    }

    public function test_administrateur_encaisse_partout(): void
    {
        [, $taxeOp] = $this->operateurAvecTaxe($this->q2, null);

        $this->sync($this->makeUser('ROLE_ADMIN'), [$this->paiement($taxeOp)])->assertOk()->assertJsonCount(1, 'data.synced');
    }
}
