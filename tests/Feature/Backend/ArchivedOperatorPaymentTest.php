<?php

namespace Tests\Feature\Backend;

use App\Models\AuditLog;
use App\Models\Operateur;
use App\Models\PaiementTaxe;
use App\Models\Parameters\Quartier;
use App\Models\Taxe;
use App\Models\TaxeOperateur;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Backend\Concerns\BuildsTaxPaymentFixtures;
use Tests\TestCase;

/**
 * BE-042 (P2) — DEC-062 (décision humaine) : l'arriéré d'un opérateur ARCHIVÉ (supprimé logiquement) reste
 * encaissable, aux mêmes règles que pour un opérateur actif. Les deux désignations (créance seule ;
 * opérateur + taxe exacte) donnent le même résultat, pour l'administrateur comme pour l'agent dans sa zone.
 * Inchangé : hors zone → 403 ; créance elle-même supprimée → 422 (BE-037).
 */
class ArchivedOperatorPaymentTest extends TestCase
{
    use BuildsTaxPaymentFixtures, RefreshDatabase;

    private Quartier $qA;

    private User $agentA;

    private User $agentB;

    private User $admin;

    private Taxe $patente;

    private Taxe $salubrite;

    private Operateur $archive;

    /** Opérateur archivé : patente 2025 (arriéré, 40 000). */
    private TaxeOperateur $arriere;

    /** Opérateur archivé : patente 2026 (50 000). */
    private TaxeOperateur $courante;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.debug' => false]);
        Carbon::setTestNow(Carbon::create(2026, 12, 14, 10));

        $this->qA = $this->quartier('BE042_A');
        [$this->agentA] = $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $this->qA]]);
        [$this->agentB] = $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $this->quartier('BE042_B')]]);
        $this->admin = $this->makeUser('ROLE_ADMIN');

        $this->patente = $this->taxe('PAT-COMM', 'TEST_Patente', 50000, 1);
        $this->salubrite = $this->taxe('TAX-SALU', 'TEST_Salubrite', 12000, 2);

        $this->archive = $this->operateur('TEST_Op_BE042_archive', $this->qA);
        $this->arriere = $this->creance($this->archive, $this->patente, 2025, 40000);
        $this->courante = $this->creance($this->archive, $this->patente, 2026, 50000);
        $this->archive->delete();
        $this->assertTrue($this->archive->fresh()->trashed());
        $this->assertFalse($this->arriere->fresh()->trashed(), 'archiver l\'opérateur ne supprime pas ses créances');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, array<string, mixed>> les désignations possibles de l'arriéré 2025 */
    private function designations(): array
    {
        return [
            'créance seule' => ['taxe_operateur_id' => $this->arriere->id],
            'créance + opérateur (id)' => ['taxe_operateur_id' => $this->arriere->id, 'operateur_id' => $this->archive->id],
            'créance + opérateur (uuid)' => ['taxe_operateur_id' => $this->arriere->id, 'operateur_id' => $this->archive->uuid],
            'opérateur (id) + taxe' => ['operateur_id' => $this->archive->id, 'selected_tax_type_id' => $this->patente->id, 'periode_fiscale' => '2025'],
            'opérateur (uuid) + taxe' => ['operateur_id' => $this->archive->uuid, 'selected_tax_type_id' => $this->patente->id, 'periode_fiscale' => '2025'],
        ];
    }

    public function test_agent_de_la_zone_et_administrateur_encaissent_l_arriere_par_toutes_les_designations(): void
    {
        $total = 0;
        foreach (['agent de la zone' => $this->agentA, 'administrateur' => $this->admin] as $qui => $user) {
            foreach ($this->designations() as $cas => $champs) {
                $res = $this->payer($this->paiement($champs + ['montant' => 1000]), $user);
                $this->assertSame(201, $res->status(), "$qui, $cas → ".$res->getContent());
                $total += 1000;
                $res->assertJsonPath('data.reste_a_payer', 40000 - $total);
            }
        }

        $this->assertSame((float) $total, (float) $this->arriere->fresh()->montant_paye);
        $this->assertSame((float) $total, (float) PaiementTaxe::where('taxe_operateur_id', $this->arriere->id)->sum('montant'));
        $this->assertSame(0.0, (float) $this->courante->fresh()->montant_paye, 'la créance 2026 n\'est pas touchée');
        $this->assertSame(2, TaxeOperateur::withTrashed()->count(), 'aucune créance créée');
        $this->assertTrue($this->archive->fresh()->trashed(), 'l\'opérateur reste archivé');
        // L'audit nomme l'opérateur archivé.
        $this->assertSame(
            ['TEST_Op_BE042_archive'],
            AuditLog::where('action', 'ENCAISSEMENT_TAXE_MOBILE')->get()->pluck('data_after.operateur')->unique()->values()->all()
        );
    }

    public function test_en_lot_les_deux_designations_sont_acceptees(): void
    {
        $paiements = array_values(array_map(fn ($champs) => $this->paiement($champs + ['montant' => 500]), $this->designations()));

        $res = $this->syncPaiements($paiements, $this->agentA);

        $res->assertOk();
        $this->assertSame([], $res->json('data.errors'), $res->getContent());
        $this->assertCount(count($paiements), $res->json('data.synced'));
        $this->assertSame(500.0 * count($paiements), (float) $this->arriere->fresh()->montant_paye);
    }

    public function test_exercice_courant_par_couple_sans_periode(): void
    {
        $res = $this->payer($this->paiement([
            'operateur_id' => $this->archive->uuid, 'selected_tax_type_id' => $this->patente->id, 'montant' => 700,
        ]), $this->agentA);

        $this->assertSame(201, $res->status(), $res->getContent());
        $this->assertSame(700.0, (float) $this->courante->fresh()->montant_paye);
        $this->assertSame(0.0, (float) $this->arriere->fresh()->montant_paye);
    }

    public function test_agent_hors_zone_403_par_toutes_les_designations_et_rien_ecrit(): void
    {
        $avant = $this->etat();

        foreach ($this->designations() as $cas => $champs) {
            $this->assert403($this->payer($this->paiement($champs), $this->agentB), $cas);
        }
        $lot = $this->syncPaiements(array_values(array_map(fn ($c) => $this->paiement($c), $this->designations())), $this->agentB);
        $this->assertSame([], $lot->json('data.synced'));
        $this->assertSame(['forbidden'], array_values(array_unique(array_column($lot->json('data.errors'), 'code'))));

        $this->assertSame($avant, $this->etat(), 'rien écrit');
    }

    public function test_memes_refus_que_pour_un_operateur_actif(): void
    {
        // Créance elle-même supprimée (BE-037) : refusée, par id comme par couple, admin comme agent.
        $supprimee = $this->creance($this->archive, $this->salubrite, 2026, 12000);
        $supprimee->delete();
        $autre = $this->operateur('TEST_Op_BE042_autre', $this->qA);
        $avant = $this->etat();

        foreach (['agent' => $this->agentA, 'administrateur' => $this->admin] as $qui => $user) {
            $this->assert422($this->payer($this->paiement(['taxe_operateur_id' => $supprimee->id]), $user), 'taxe_operateur_id', "$qui, supprimée par id");
            $this->assert422($this->payer($this->paiement([
                'operateur_id' => $this->archive->id, 'selected_tax_type_id' => $this->salubrite->id,
            ]), $user), 'taxe_operateur_id', "$qui, supprimée par couple");
            // Exercice sans créance.
            $this->assert422($this->payer($this->paiement([
                'operateur_id' => $this->archive->id, 'selected_tax_type_id' => $this->patente->id, 'periode_fiscale' => '2024',
            ]), $user), 'taxe_operateur_id', "$qui, exercice sans créance");
            // Opérateur contradictoire.
            $this->assert422($this->payer($this->paiement([
                'taxe_operateur_id' => $this->arriere->id, 'operateur_id' => $autre->id,
            ]), $user), 'taxe_operateur_id', "$qui, opérateur contradictoire");
        }

        $this->assertSame($avant, $this->etat(), 'rien écrit');
        $this->assertSame(3, TaxeOperateur::withTrashed()->count(), 'aucune créance créée ni restaurée');
        $this->assertTrue($supprimee->fresh()->trashed());
    }

    /**
     * Même vérification avec le filtre de périmètre du modèle Operateur ACTIF, comme sous HTTP réel
     * (UserRecordFilterScope est neutralisé « en console », donc dans phpunit par défaut).
     */
    public function test_avec_le_filtre_de_perimetre_actif_comme_en_http_reel(): void
    {
        (fn () => $this->isRunningInConsole = false)->call($this->app);

        try {
            foreach ($this->designations() as $cas => $champs) {
                $res = $this->payer($this->paiement($champs + ['montant' => 1000]), $this->agentA);
                $this->assertSame(201, $res->status(), "agent de la zone, $cas → ".$res->getContent());
            }
            $avant = $this->etat();
            foreach ($this->designations() as $cas => $champs) {
                $res = $this->payer($this->paiement($champs), $this->agentB);
                // Hors zone : jamais accepté. Par créance → 403 ; par opérateur + taxe, le filtre du modèle masque
                // l'opérateur → 422 « introuvable », identique à un opérateur inexistant (comportement antérieur).
                $this->assertSame(isset($champs['taxe_operateur_id']) ? 403 : 422, $res->status(), "hors zone, $cas → ".$res->getContent());
            }
            $this->assertSame($avant, $this->etat(), 'rien écrit hors zone');
        } finally {
            (fn () => $this->isRunningInConsole = true)->call($this->app);
        }

        $this->assertSame(5000.0, (float) $this->arriere->fresh()->montant_paye);
    }
}
