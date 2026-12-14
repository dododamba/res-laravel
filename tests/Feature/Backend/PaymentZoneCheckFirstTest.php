<?php

namespace Tests\Feature\Backend;

use App\Enums\TaxeStatut;
use App\Models\Affectation;
use App\Models\Operateur;
use App\Models\Parameters\Quartier;
use App\Models\Taxe;
use App\Models\TaxeOperateur;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Backend\Concerns\BuildsTaxPaymentFixtures;
use Tests\TestCase;

/**
 * SEC-029 (P3) : le contrôle de zone passe AVANT tout contrôle qui renseigne sur l'état d'une créance.
 * Hors zone → 403 `forbidden`, que la créance soit encaissable, soldée ou supprimée, et aussi au rejeu
 * d'un uuid de paiement déjà accepté (le reçu d'une autre zone n'est pas renvoyé).
 * Inchangé : rejeu idempotent pour l'agent de la zone, l'encaisseur d'origine et l'administrateur ;
 * dans la zone, créance soldée ou supprimée → 422.
 */
class PaymentZoneCheckFirstTest extends TestCase
{
    use BuildsTaxPaymentFixtures, RefreshDatabase;

    private Quartier $qA;

    private Quartier $qB;

    private User $agentA;

    private User $agentB;

    private User $admin;

    private Taxe $patente;

    private Taxe $salubrite;

    private Taxe $odp;

    private Operateur $opA;

    private Operateur $opB;

    private TaxeOperateur $cA;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.debug' => false]);
        Carbon::setTestNow(Carbon::create(2026, 12, 14, 10));

        $this->qA = $this->quartier('SEC029_A');
        $this->qB = $this->quartier('SEC029_B');
        [$this->agentA] = $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $this->qA]]);
        [$this->agentB] = $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $this->qB]]);
        $this->admin = $this->makeUser('ROLE_ADMIN');

        $this->patente = $this->taxe('PAT-COMM', 'TEST_Patente', 50000, 1);
        $this->salubrite = $this->taxe('TAX-SALU', 'TEST_Salubrite', 12000, 2);
        $this->odp = $this->taxe('ODP', 'TEST_Taxe ODP', 15000, 3);

        $this->opA = $this->operateur('TEST_Op_SEC029_A', $this->qA);
        $this->opB = $this->operateur('TEST_Op_SEC029_B', $this->qB);
        $this->cA = $this->creance($this->opA, $this->patente, 2026, 50000);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function soldee(Operateur $op): TaxeOperateur
    {
        $c = $this->creance($op, $this->salubrite, 2026, 12000);
        $c->update(['montant_paye' => 12000, 'reste_a_payer' => 0, 'statut' => TaxeStatut::SOLDE]);

        return $c;
    }

    private function supprimee(Operateur $op): TaxeOperateur
    {
        $c = $this->creance($op, $this->odp, 2026, 15000);
        $c->delete();

        return $c;
    }

    public function test_hors_zone_creance_soldee_ou_supprimee_403_par_id_et_par_couple(): void
    {
        $soldee = $this->soldee($this->opB);
        $supprimee = $this->supprimee($this->opB);
        $avant = $this->etat();

        $this->assert403($this->payer($this->paiement(['taxe_operateur_id' => $soldee->id]), $this->agentA), 'soldée par id');
        $this->assert403($this->payer($this->paiement(['taxe_operateur_id' => $supprimee->id]), $this->agentA), 'supprimée par id');
        $this->assert403($this->payer($this->paiement([
            'operateur_id' => $this->opB->id, 'selected_tax_type_id' => $this->salubrite->id,
        ]), $this->agentA), 'soldée par couple');
        $this->assert403($this->payer($this->paiement([
            'operateur_id' => $this->opB->uuid, 'selected_tax_type_id' => $this->odp->id,
        ]), $this->agentA), 'supprimée par couple');
        // Créance d'une autre zone accompagnée d'un opérateur de la zone de l'agent : la zone d'abord.
        $this->assert403($this->payer($this->paiement([
            'taxe_operateur_id' => $soldee->id, 'operateur_id' => $this->opA->id,
        ]), $this->agentA), 'soldée par id + opérateur contradictoire');

        $this->assertSame($avant, $this->etat(), 'rien écrit');
    }

    public function test_hors_zone_en_lot_code_forbidden_pour_soldee_et_supprimee(): void
    {
        $soldee = $this->soldee($this->opB);
        $supprimee = $this->supprimee($this->opB);
        $avant = $this->etat();

        $res = $this->syncPaiements([
            $this->paiement(['taxe_operateur_id' => $soldee->id]),
            $this->paiement(['taxe_operateur_id' => $supprimee->id]),
        ], $this->agentA);

        $res->assertOk();
        $this->assertSame([], $res->json('data.synced'));
        $this->assertSame(['forbidden', 'forbidden'], array_column($res->json('data.errors'), 'code'));
        $this->assertSame($avant, $this->etat(), 'rien écrit');
    }

    public function test_dans_la_zone_creance_soldee_ou_supprimee_reste_422(): void
    {
        $soldee = $this->soldee($this->opA);
        $supprimee = $this->supprimee($this->opA);
        $avant = $this->etat();

        $this->assert422($this->payer($this->paiement(['taxe_operateur_id' => $soldee->id]), $this->agentA), 'taxe_operateur_id', 'soldée');
        $this->assert422($this->payer($this->paiement(['taxe_operateur_id' => $supprimee->id]), $this->agentA), 'taxe_operateur_id', 'supprimée');

        $this->assertSame($avant, $this->etat(), 'rien écrit');
    }

    public function test_rejeu_par_un_agent_d_une_autre_zone_403_sans_recu_unitaire_et_en_lot(): void
    {
        $p = $this->paiement(['taxe_operateur_id' => $this->cA->id, 'montant' => 500]);
        $premier = $this->payer($p, $this->agentA);
        $this->assertSame(201, $premier->status(), $premier->getContent());
        $recu = $premier->json('data.numero_recu');
        $avant = $this->etat();

        $rejeu = $this->payer($p, $this->agentB);
        $this->assert403($rejeu, 'rejeu hors zone');
        $this->assertStringNotContainsString($recu, $rejeu->getContent(), 'reçu non divulgué');
        $this->assertNull($rejeu->json('data.numero_recu'));

        $lot = $this->syncPaiements([$p], $this->agentB);
        $lot->assertOk();
        $this->assertSame([], $lot->json('data.synced'));
        $this->assertSame('forbidden', $lot->json('data.errors.0.code'));
        $this->assertStringNotContainsString($recu, $lot->getContent(), 'reçu non divulgué en lot');

        $this->assertSame($avant, $this->etat(), 'rien écrit');
    }

    public function test_rejeu_idempotent_inchange_pour_l_agent_de_la_zone_et_l_administrateur(): void
    {
        $p = $this->paiement(['taxe_operateur_id' => $this->cA->id, 'montant' => 500]);
        $premier = $this->payer($p, $this->agentA);
        $this->assertSame(201, $premier->status(), $premier->getContent());
        $recu = $premier->json('data.numero_recu');
        $avant = $this->etat();

        // Un autre agent de la même zone.
        [$collegue] = $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $this->qA]]);

        foreach (['encaisseur' => $this->agentA, 'collègue de la zone' => $collegue, 'administrateur' => $this->admin] as $qui => $user) {
            $rejeu = $this->payer($p, $user);
            $this->assertSame($premier->status(), $rejeu->status(), $qui.' → '.$rejeu->getContent());
            $rejeu->assertJsonPath('data.numero_recu', $recu)->assertJsonPath('data.reste_a_payer', $premier->json('data.reste_a_payer'));

            $lot = $this->syncPaiements([$p], $user);
            $lot->assertJsonPath('data.synced.0.numero_recu', $recu);
            $this->assertSame([], $lot->json('data.errors'), $qui);
        }

        $this->assertSame($avant, $this->etat(), 'aucune double imputation');
    }

    /**
     * L'encaisseur d'origine dont l'affectation a pris fin entre l'encaissement et l'envoi (file hors ligne)
     * retrouve son propre reçu : il le détient déjà, et sans cela sa file resterait en erreur pour un
     * paiement bien enregistré.
     */
    public function test_rejeu_par_l_encaisseur_d_origine_sorti_de_la_zone_renvoie_son_recu(): void
    {
        $p = $this->paiement(['taxe_operateur_id' => $this->cA->id, 'montant' => 500]);
        $premier = $this->payer($p, $this->agentA);
        $this->assertSame(201, $premier->status(), $premier->getContent());
        Affectation::where('agent_id', $this->agentA->agent->id)->update(['date_fin' => now()->subDays(2)]);
        // Le périmètre est mis en cache par instance de service, donc par requête en production ; ici le
        // contrôleur (et son service) survit d'un appel à l'autre : on le renouvelle.
        foreach ($this->app['router']->getRoutes() as $route) {
            $route->flushController();
        }
        $avant = $this->etat();

        // Sorti de la zone : un NOUVEL encaissement est bien refusé…
        $this->assert403($this->payer($this->paiement(['taxe_operateur_id' => $this->cA->id]), $this->agentA->fresh()), 'nouvel encaissement');
        // … mais le rejeu de son propre paiement lui renvoie son reçu.
        $rejeu = $this->payer($p, $this->agentA->fresh());
        $this->assertSame(201, $rejeu->status(), $rejeu->getContent());
        $rejeu->assertJsonPath('data.numero_recu', $premier->json('data.numero_recu'));

        $this->assertSame($avant, $this->etat(), 'rien écrit');
    }
}
