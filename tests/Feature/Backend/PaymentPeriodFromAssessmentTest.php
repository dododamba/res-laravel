<?php

namespace Tests\Feature\Backend;

use App\Models\AuditLog;
use App\Models\Operateur;
use App\Models\PaiementTaxe;
use App\Models\Taxe;
use App\Models\TaxeOperateur;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Backend\Concerns\BuildsTaxPaymentFixtures;
use Tests\TestCase;

/**
 * BE-041 (P2) — DEC-069 : la période enregistrée d'un paiement mobile (et reprise dans l'audit) est celle de
 * la créance imputée, jamais l'année civile du jour ni un exercice contradictoire transmis par le mobile.
 * `selected_tax_type_id` reste ignoré quand la créance est désignée par son id (les appareils non mis à jour
 * envoient encore un libellé local).
 */
class PaymentPeriodFromAssessmentTest extends TestCase
{
    use BuildsTaxPaymentFixtures, RefreshDatabase;

    private User $agent;

    private Taxe $patente;

    private Taxe $salubrite;

    private Operateur $op;

    private TaxeOperateur $c2025;

    private TaxeOperateur $c2026;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.debug' => false]);
        Carbon::setTestNow(Carbon::create(2026, 12, 14, 10));

        $q = $this->quartier('BE041_A');
        [$this->agent] = $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $q]]);
        $this->patente = $this->taxe('PAT-COMM', 'TEST_Patente', 50000, 1);
        $this->salubrite = $this->taxe('TAX-SALU', 'TEST_Salubrite', 12000, 2);
        $this->op = $this->operateur('TEST_Op_BE041', $q);
        $this->c2025 = $this->creance($this->op, $this->patente, 2025, 40000);
        $this->c2026 = $this->creance($this->op, $this->patente, 2026, 50000);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function periodeEnregistree(array $champs): array
    {
        $body = $this->paiement($champs + ['montant' => 100]);
        $res = $this->payer($body, $this->agent);
        $this->assertSame(201, $res->status(), json_encode($champs).' → '.$res->getContent());
        $paiement = PaiementTaxe::where('uuid', $body['uuid'])->firstOrFail();
        $audit = AuditLog::where('action', 'ENCAISSEMENT_TAXE_MOBILE')->where('object_id', $paiement->id)->firstOrFail();

        return [$paiement->taxe_operateur_id, $paiement->periode, $audit->data_after['periode']];
    }

    public function test_creance_par_id_sans_periode_la_periode_est_l_exercice_de_la_creance(): void
    {
        // Avant correction : « 2026 » (année civile du jour) pour la créance 2025.
        $this->assertSame([$this->c2025->id, '2025', '2025'], $this->periodeEnregistree(['taxe_operateur_id' => $this->c2025->id]));
        $this->assertSame([$this->c2026->id, '2026', '2026'], $this->periodeEnregistree(['taxe_operateur_id' => $this->c2026->id]));
    }

    public function test_periode_du_meme_exercice_acceptee_format_plus_fin_conserve(): void
    {
        $this->assertSame([$this->c2025->id, '2025', '2025'], $this->periodeEnregistree(['taxe_operateur_id' => $this->c2025->id, 'periode_fiscale' => '2025']));
        $this->assertSame([$this->c2025->id, '2025-T1', '2025-T1'], $this->periodeEnregistree(['taxe_operateur_id' => $this->c2025->id, 'periode_fiscale' => '2025-T1']));
    }

    public function test_couple_operateur_taxe_la_periode_est_l_exercice_de_la_creance_imputee(): void
    {
        $couple = ['operateur_id' => $this->op->id, 'selected_tax_type_id' => $this->patente->id];

        $this->assertSame([$this->c2026->id, '2026', '2026'], $this->periodeEnregistree($couple));
        $this->assertSame([$this->c2025->id, '2025', '2025'], $this->periodeEnregistree($couple + ['periode_fiscale' => '2025']));
        $this->assertSame([$this->c2025->id, '2025-T1', '2025-T1'], $this->periodeEnregistree($couple + ['periode_fiscale' => '2025-T1']));
    }

    public function test_selected_tax_type_id_contradictoire_reste_ignore_quand_la_creance_est_designee_par_id(): void
    {
        foreach (['id d\'une autre taxe' => $this->salubrite->id, 'libellé local d\'un ancien appareil' => 'taxe_odp'] as $cas => $type) {
            [$creance, $periode] = $this->periodeEnregistree(['taxe_operateur_id' => $this->c2025->id, 'selected_tax_type_id' => $type]);
            $this->assertSame($this->c2025->id, $creance, $cas);
            $this->assertSame('2025', $periode, $cas);
        }
        $this->assertSame(2, TaxeOperateur::withTrashed()->count(), 'aucune créance créée');
    }

    public function test_periode_d_un_autre_exercice_que_la_creance_422_et_rien_ecrit(): void
    {
        $avant = $this->etat();

        foreach ([
            'créance 2025, période 2026' => ['taxe_operateur_id' => $this->c2025->id, 'periode_fiscale' => '2026'],
            'créance 2025, période 2026-T1' => ['taxe_operateur_id' => $this->c2025->id, 'periode_fiscale' => '2026-T1'],
            'créance 2026, période 2025' => ['taxe_operateur_id' => $this->c2026->id, 'periode_fiscale' => '2025'],
            'créance 2025, opérateur et taxe cohérents, période 2026' => [
                'taxe_operateur_id' => $this->c2025->id, 'operateur_id' => $this->op->uuid,
                'selected_tax_type_id' => $this->patente->id, 'periode_fiscale' => '2026',
            ],
            'période sans année en tête' => ['taxe_operateur_id' => $this->c2025->id, 'periode_fiscale' => 'T1-2025'],
        ] as $cas => $champs) {
            $this->assert422($this->payer($this->paiement($champs), $this->agent), 'periode_fiscale', $cas);
        }

        $lot = $this->syncPaiements([
            $refuse = $this->paiement(['taxe_operateur_id' => $this->c2025->id, 'periode_fiscale' => '2026']),
        ], $this->agent);
        $lot->assertOk();
        $this->assertSame([], $lot->json('data.synced'));
        $this->assertSame($refuse['uuid'], $lot->json('data.errors.0.uuid'));
        $this->assertSame('validation_failed', $lot->json('data.errors.0.code'));

        $this->assertSame($avant, $this->etat(), 'rien écrit');
    }

    public function test_lot_mixte_la_periode_refusee_ne_bloque_pas_les_autres_paiements(): void
    {
        $res = $this->syncPaiements([
            $ok = $this->paiement(['taxe_operateur_id' => $this->c2025->id, 'periode_fiscale' => '2025', 'montant' => 300]),
            $ko = $this->paiement(['taxe_operateur_id' => $this->c2025->id, 'periode_fiscale' => '2026', 'montant' => 400]),
        ], $this->agent);

        $res->assertOk();
        $this->assertSame([$ok['uuid']], array_column($res->json('data.synced'), 'uuid'));
        $this->assertSame([$ko['uuid']], array_column($res->json('data.errors'), 'uuid'));
        $this->assertSame(300.0, (float) $this->c2025->fresh()->montant_paye);
        $this->assertSame(['2025'], PaiementTaxe::pluck('periode')->all());
    }
}
