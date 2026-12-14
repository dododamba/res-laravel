<?php

namespace Tests\Feature\Verification;

use App\Enums\TaxeStatut;
use App\Models\AuditLog;
use App\Models\HistoriquePaiement;
use App\Models\Operateur;
use App\Models\PaiementTaxe;
use App\Models\Parameters\Quartier;
use App\Models\Taxe;
use App\Models\TaxeOperateur;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\Concerns\CreatesFieldAgents;
use Tests\TestCase;

/**
 * BE-002 (P0, a01 `5c71710`) — vérification indépendante a11, sans modifier `app/`.
 *
 * Contrat gelé §3.9-3.10 : un paiement mobile n'est imputé qu'à la créance désignée exactement
 * (`taxe_operateur_id`, ou `operateur_id` + `selected_tax_type_id` = id exact de la taxe, créance existante de
 * l'exercice) ; sinon 422 `validation_failed` (`errors.taxe_operateur_id`), sans repli ni création de créance.
 * Opérateur hors périmètre de l'encaisseur → 403 `forbidden`.
 *
 * Complète `tests/Feature/Backend/ExactAssessmentPaymentTest.php` (a01, 8 tests joués en administrateur) par ce
 * qu'ils ne couvrent pas : encaisseur NON administrateur avec zone, créance hors zone, créance supprimée,
 * opérateur contradictoire (id et uuid), exercices multiples, lot mixte avec soldes exacts, rejeux, valeurs
 * limites de `taxe_operateur_id`, absence de création de créance au paiement.
 *
 * Jeu de données (TEST_) : quartier A (zone de l'agent) et quartier B (hors zone). Le catalogue contient une
 * taxe ODP active placée en tête (`ordre` 0) SANS créance : c'était la cible du repli « première taxe active ».
 */
class Be002ExactAssessmentVerificationTest extends TestCase
{
    use CreatesFieldAgents, RefreshDatabase;

    private Quartier $qA;

    private Quartier $qB;

    private User $agentUser;

    private User $admin;

    private Taxe $odp;

    private Taxe $patente;

    private Taxe $salubrite;

    private Operateur $opA;

    private Operateur $opA2;

    private Operateur $opB;

    /** opA : patente 2026 (50 000). */
    private TaxeOperateur $cA2026;

    /** opA : patente 2025 (40 000). */
    private TaxeOperateur $cA2025;

    /** opA2 : salubrité 2026 (12 000). */
    private TaxeOperateur $cA2;

    /** opB (hors zone) : patente 2026 (50 000). */
    private TaxeOperateur $cB;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.debug' => false]);
        Carbon::setTestNow(Carbon::create(2026, 12, 14, 10));

        $this->qA = $this->quartier('BE002_A');
        $this->qB = $this->quartier('BE002_B');
        [$this->agentUser] = $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $this->qA]]);
        $this->admin = $this->makeUser('ROLE_ADMIN');

        $this->odp = $this->taxe('ODP', 'TEST_Taxe ODP', 15000, 0);
        $this->patente = $this->taxe('PAT-COMM', 'TEST_Patente', 50000, 1);
        $this->salubrite = $this->taxe('TAX-SALU', 'TEST_Salubrite', 12000, 2);

        $this->opA = $this->operateur('TEST_Op_A', $this->qA);
        $this->opA2 = $this->operateur('TEST_Op_A2', $this->qA);
        $this->opB = $this->operateur('TEST_Op_B', $this->qB);

        $this->cA2026 = $this->creance($this->opA, $this->patente, 2026, 50000);
        $this->cA2025 = $this->creance($this->opA, $this->patente, 2025, 40000);
        $this->cA2 = $this->creance($this->opA2, $this->salubrite, 2026, 12000);
        $this->cB = $this->creance($this->opB, $this->patente, 2026, 50000);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ─── Jeu de données ──────────────────────────────────────────────────────

    private function taxe(string $code, string $nom, int $montant, int $ordre): Taxe
    {
        // `uuid` volontairement différent de `id` : le contrat désigne la taxe par son id.
        return Taxe::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'code' => $code, 'nom' => $nom,
            'montant' => $montant, 'mode_calcul' => 'fixe', 'periodicite' => 'annuelle', 'actif' => true, 'ordre' => $ordre,
        ]);
    }

    private function operateur(string $nom, Quartier $quartier): Operateur
    {
        // `uuid` différent de `id` : les deux formes d'`operateur_id` sont réellement distinctes.
        return Operateur::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'nom_commercial' => $nom,
            'quartier_id' => $quartier->id, 'effectif_total' => 1, 'statut' => 'valide',
        ]);
    }

    private function creance(Operateur $op, Taxe $taxe, int $annee, int $montant, ?string $id = null): TaxeOperateur
    {
        $id ??= (string) Str::uuid();

        return TaxeOperateur::create([
            'id' => $id, 'uuid' => $id, 'operateur_id' => $op->id, 'taxe_id' => $taxe->id, 'annee_fiscale' => $annee,
            'montant_attendu' => $montant, 'montant_paye' => 0, 'reste_a_payer' => $montant,
            'date_limite' => Carbon::create($annee, 12, 31), 'statut' => TaxeStatut::A_PAYER,
        ]);
    }

    private function paiement(array $champs): array
    {
        return array_merge(['uuid' => (string) Str::uuid(), 'montant' => 1000, 'mode_paiement' => 'Espèces'], $champs);
    }

    private function payer(array $body, ?User $user = null): TestResponse
    {
        $this->resetAuth();

        return $this->actingAs($user ?? $this->agentUser, 'sanctum')->postJson('/api/v1/tax-payments', $body);
    }

    private function sync(array $payments, ?User $user = null): TestResponse
    {
        $this->resetAuth();

        return $this->actingAs($user ?? $this->agentUser, 'sanctum')->postJson('/api/v1/tax-payments/sync', ['payments' => $payments]);
    }

    // ─── Photographie de tout ce qu'un paiement peut écrire ──────────────────

    /** État complet des tables touchées par un encaissement (créances supprimées comprises). */
    private function etat(): array
    {
        return [
            'paiements' => PaiementTaxe::withTrashed()->count(),
            'historique' => HistoriquePaiement::count(),
            'audit_encaissement' => AuditLog::where('action', 'ENCAISSEMENT_TAXE_MOBILE')->count(),
            'creances' => TaxeOperateur::withTrashed()->orderBy('id')->get()
                ->map(fn (TaxeOperateur $c) => implode('|', [
                    $c->id, $c->operateur_id, $c->taxe_id, $c->annee_fiscale,
                    (float) $c->montant_attendu, (float) $c->montant_paye, (float) $c->reste_a_payer,
                    $c->statut->value, $c->trashed() ? 'supprimee' : 'active',
                ]))->all(),
        ];
    }

    private function assertRienEcrit(array $avant, string $contexte = ''): void
    {
        $this->assertSame($avant, $this->etat(), 'Aucune écriture attendue (paiement, historique, audit, créance). '.$contexte);
    }

    private function assert422Creance(TestResponse $res, string $contexte = ''): void
    {
        $this->assertSame(422, $res->status(), $contexte.' → '.$res->getContent());
        $res->assertJsonPath('success', false)
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonStructure(['errors' => ['taxe_operateur_id']]);
    }

    private function assert403(TestResponse $res, string $contexte = ''): void
    {
        $this->assertSame(403, $res->status(), $contexte.' → '.$res->getContent());
        $res->assertJsonPath('success', false)->assertJsonPath('code', 'forbidden');
    }

    private function assertSolde(TaxeOperateur $creance, float $paye, float $reste, string $contexte = ''): void
    {
        $c = $creance->fresh();
        $this->assertSame($paye, (float) $c->montant_paye, "montant_paye $contexte");
        $this->assertSame($reste, (float) $c->reste_a_payer, "reste_a_payer $contexte");
        $this->assertSame($paye, (float) PaiementTaxe::where('taxe_operateur_id', $c->id)->sum('montant'), "somme des paiements $contexte");
    }

    private function erreurDuLot(TestResponse $res, string $uuid): array
    {
        foreach ($res->json('data.errors') ?? [] as $e) {
            if (($e['uuid'] ?? null) === $uuid) {
                return $e;
            }
        }
        $this->fail("Pas d'erreur pour $uuid dans le lot : ".$res->getContent());
    }

    // ─── Témoin : la désignation exacte fonctionne pour l'agent de la zone ───

    public function test_temoin_agent_de_la_zone_encaisse_la_creance_exacte_par_id_et_par_couple(): void
    {
        $r1 = $this->payer($this->paiement(['taxe_operateur_id' => $this->cA2026->id, 'montant' => 1500]));
        $this->assertSame(201, $r1->status(), $r1->getContent());
        $r1->assertJsonPath('data.reste_a_payer', 48500);

        $r2 = $this->payer($this->paiement([
            'operateur_id' => $this->opA2->uuid, 'selected_tax_type_id' => $this->salubrite->id, 'montant' => 2000,
        ]));
        $this->assertSame(201, $r2->status(), $r2->getContent());

        $this->assertSolde($this->cA2026, 1500.0, 48500.0);
        $this->assertSolde($this->cA2, 2000.0, 10000.0);
        $this->assertSolde($this->cA2025, 0.0, 40000.0);
        $this->assertSolde($this->cB, 0.0, 50000.0);
        $this->assertSame(4, TaxeOperateur::withTrashed()->count(), 'aucune créance créée');
        // SEC-005 : encaisseur = agent du jeton.
        $this->assertSame([$this->agentUser->agent->id], PaiementTaxe::pluck('agent_id')->unique()->values()->all());
    }

    // ─── (a) Créance hors de la zone de l'agent ──────────────────────────────

    public function test_a_creance_hors_zone_designee_par_id_403_et_rien_ecrit(): void
    {
        $avant = $this->etat();

        $this->assert403($this->payer($this->paiement(['taxe_operateur_id' => $this->cB->id])), 'id seul');
        $this->assert403($this->payer($this->paiement(['taxe_operateur_id' => $this->cB->id, 'operateur_id' => $this->opB->id])), 'id + opérateur');
        $this->assert403($this->payer($this->paiement(['taxe_operateur_id' => $this->cB->id, 'operateur_id' => $this->opB->uuid])), 'id + uuid opérateur');

        $this->assertRienEcrit($avant);
    }

    public function test_a_creance_hors_zone_designee_par_couple_403_et_rien_ecrit(): void
    {
        $avant = $this->etat();

        foreach ([$this->opB->id, $this->opB->uuid] as $ref) {
            // Créance existante hors zone.
            $this->assert403($this->payer($this->paiement(['operateur_id' => $ref, 'selected_tax_type_id' => $this->patente->id])), 'couple existant');
            // Taxe sans créance hors zone : même réponse (l'existence de la créance n'est pas révélée), aucune création.
            $this->assert403($this->payer($this->paiement(['operateur_id' => $ref, 'selected_tax_type_id' => $this->odp->id])), 'couple sans créance');
            $this->assert403($this->payer($this->paiement(['operateur_id' => $ref, 'selected_tax_type_id' => 'taxe_odp'])), 'libellé');
        }

        $this->assertRienEcrit($avant);
    }

    public function test_a_creance_hors_zone_dans_un_lot_code_forbidden_et_rien_ecrit(): void
    {
        $avant = $this->etat();
        $parId = $this->paiement(['taxe_operateur_id' => $this->cB->id]);
        $parCouple = $this->paiement(['operateur_id' => $this->opB->id, 'selected_tax_type_id' => $this->patente->id]);

        $res = $this->sync([$parId, $parCouple])->assertOk();

        $res->assertJsonCount(0, 'data.synced')->assertJsonCount(2, 'data.errors');
        $this->assertSame('forbidden', $this->erreurDuLot($res, $parId['uuid'])['code']);
        $this->assertSame('forbidden', $this->erreurDuLot($res, $parCouple['uuid'])['code']);
        $this->assertRienEcrit($avant);
    }

    /**
     * L'agent hors zone ne peut pas faire glisser le paiement vers SA zone en trichant sur `operateur_id` :
     * créance de B + opérateur de A (dans sa zone) → refus, rien d'écrit ni sur B ni sur A.
     */
    public function test_a_creance_hors_zone_avec_operateur_de_la_zone_refuse_et_rien_ecrit(): void
    {
        $avant = $this->etat();

        foreach ([$this->opA->id, $this->opA->uuid] as $ref) {
            $res = $this->payer($this->paiement([
                'taxe_operateur_id' => $this->cB->id, 'operateur_id' => $ref, 'selected_tax_type_id' => $this->patente->id,
            ]));
            $this->assertContains($res->status(), [403, 422], $res->getContent());
        }

        $this->assertRienEcrit($avant);
    }

    // ─── (b) Créance supprimée logiquement ───────────────────────────────────

    public function test_b_creance_soft_supprimee_422_par_id_par_couple_et_en_lot_sans_restauration_ni_recreation(): void
    {
        $this->cA2026->delete();
        $avant = $this->etat();

        $this->assert422Creance($this->payer($this->paiement(['taxe_operateur_id' => $this->cA2026->id])), 'id');
        $this->assert422Creance($this->payer($this->paiement(['taxe_operateur_id' => $this->cA2026->id, 'operateur_id' => $this->opA->id])), 'id + opérateur');
        $this->assert422Creance($this->payer($this->paiement([
            'operateur_id' => $this->opA->id, 'selected_tax_type_id' => $this->patente->id,
        ])), 'couple, exercice courant');
        $this->assert422Creance($this->payer($this->paiement([
            'operateur_id' => $this->opA->uuid, 'selected_tax_type_id' => $this->patente->id, 'periode_fiscale' => '2026',
        ])), 'couple, exercice explicite');
        // Même refus pour un administrateur (ce n'est pas un contrôle de zone).
        $this->assert422Creance($this->payer($this->paiement(['taxe_operateur_id' => $this->cA2026->id]), $this->admin), 'admin');

        $p = $this->paiement(['taxe_operateur_id' => $this->cA2026->id]);
        $lot = $this->sync([$p])->assertOk();
        $lot->assertJsonCount(0, 'data.synced');
        $this->assertSame('validation_failed', $this->erreurDuLot($lot, $p['uuid'])['code']);

        $this->assertRienEcrit($avant);
        $this->assertTrue(TaxeOperateur::withTrashed()->find($this->cA2026->id)->trashed(), 'pas de restauration');
        $this->assertSame(2, TaxeOperateur::withTrashed()->where('operateur_id', $this->opA->id)->count(), 'pas de recréation');
        // La créance 2025 du même opérateur et de la même taxe n'a pas servi de repli.
        $this->assertSolde($this->cA2025, 0.0, 40000.0);
    }

    // ─── (c) `taxe_operateur_id` valide mais `operateur_id` d'un autre opérateur ─

    public function test_c_creance_valide_mais_operateur_d_un_autre_par_id_et_par_uuid_422(): void
    {
        $avant = $this->etat();

        // opA2 est dans la zone et possède lui-même une créance : le refus ne doit rien au contrôle de zone.
        $this->assert422Creance($this->payer($this->paiement(['taxe_operateur_id' => $this->cA2026->id, 'operateur_id' => $this->opA2->id])), 'autre opérateur par id');
        $this->assert422Creance($this->payer($this->paiement(['taxe_operateur_id' => $this->cA2026->id, 'operateur_id' => $this->opA2->uuid])), 'autre opérateur par uuid');
        // Opérateur inexistant.
        $this->assert422Creance($this->payer($this->paiement(['taxe_operateur_id' => $this->cA2026->id, 'operateur_id' => (string) Str::uuid()])), 'opérateur inconnu');
        // Opérateur contradictoire + couple qui désignerait une créance valide de cet autre opérateur : pas de repli.
        $this->assert422Creance($this->payer($this->paiement([
            'taxe_operateur_id' => $this->cA2026->id, 'operateur_id' => $this->opA2->id, 'selected_tax_type_id' => $this->salubrite->id,
        ])), 'contradiction + couple valide');
        // Idem en administrateur et en lot.
        $this->assert422Creance($this->payer($this->paiement(['taxe_operateur_id' => $this->cA2026->id, 'operateur_id' => $this->opA2->uuid]), $this->admin), 'admin');
        $p = $this->paiement(['taxe_operateur_id' => $this->cA2026->id, 'operateur_id' => $this->opA2->uuid]);
        $lot = $this->sync([$p])->assertOk();
        $this->assertSame('validation_failed', $this->erreurDuLot($lot, $p['uuid'])['code']);

        $this->assertRienEcrit($avant);
    }

    public function test_c_temoin_operateur_coherent_par_id_et_par_uuid_accepte(): void
    {
        $this->assertSame(201, $this->payer($this->paiement(['taxe_operateur_id' => $this->cA2026->id, 'operateur_id' => $this->opA->id]))->status());
        $this->assertSame(201, $this->payer($this->paiement(['taxe_operateur_id' => $this->cA2026->id, 'operateur_id' => $this->opA->uuid]))->status());

        $this->assertSolde($this->cA2026, 2000.0, 48000.0);
        $this->assertSolde($this->cA2025, 0.0, 40000.0);
    }

    // ─── (d) Exercices fiscaux ───────────────────────────────────────────────

    public function test_d_couple_sur_un_exercice_sans_creance_422_et_la_creance_de_l_autre_exercice_reste_intacte(): void
    {
        // opA2 n'a la salubrité que pour 2026 ; on lui ajoute une patente 2025 seulement.
        $patente2025 = $this->creance($this->opA2, $this->patente, 2025, 40000);
        $avant = $this->etat();

        // Patente : seule la créance 2025 existe → exercice courant (2026) implicite ou explicite refusé.
        $this->assert422Creance($this->payer($this->paiement([
            'operateur_id' => $this->opA2->id, 'selected_tax_type_id' => $this->patente->id,
        ])), 'exercice courant implicite');
        $this->assert422Creance($this->payer($this->paiement([
            'operateur_id' => $this->opA2->id, 'selected_tax_type_id' => $this->patente->id, 'periode_fiscale' => '2026',
        ])), 'exercice 2026 explicite');
        // Salubrité : seule la créance 2026 existe → exercices 2025 et 2027 refusés.
        foreach (['2025', '2027'] as $annee) {
            $this->assert422Creance($this->payer($this->paiement([
                'operateur_id' => $this->opA2->uuid, 'selected_tax_type_id' => $this->salubrite->id, 'periode_fiscale' => $annee,
            ])), "salubrité $annee");
        }
        // Exercice illisible : pas d'imputation devinée sur l'exercice courant.
        $this->assert422Creance($this->payer($this->paiement([
            'operateur_id' => $this->opA2->uuid, 'selected_tax_type_id' => $this->salubrite->id, 'periode_fiscale' => 'T1',
        ])), 'exercice illisible');

        $this->assertRienEcrit($avant);
        $this->assertSolde($patente2025, 0.0, 40000.0);
        $this->assertSame(0, TaxeOperateur::withTrashed()->where('operateur_id', $this->opA2->id)->where('taxe_id', $this->patente->id)->where('annee_fiscale', 2026)->count());
    }

    public function test_d_deux_exercices_existants_le_couple_impute_exactement_celui_demande(): void
    {
        $this->assertSame(201, $this->payer($this->paiement([
            'operateur_id' => $this->opA->id, 'selected_tax_type_id' => $this->patente->id, 'periode_fiscale' => '2025', 'montant' => 700,
        ]))->status());
        $this->assertSolde($this->cA2025, 700.0, 39300.0, '2025');
        $this->assertSolde($this->cA2026, 0.0, 50000.0, '2026');

        // Sans exercice : année civile courante (DEC-032) = 2026 au 14/12/2026.
        $this->assertSame(201, $this->payer($this->paiement([
            'operateur_id' => $this->opA->uuid, 'selected_tax_type_id' => $this->patente->id, 'montant' => 300,
        ]))->status());
        $this->assertSolde($this->cA2025, 700.0, 39300.0, '2025');
        $this->assertSolde($this->cA2026, 300.0, 49700.0, '2026');
    }

    /** `taxe_operateur_id` prime : la créance désignée est imputée, pas celle de l'exercice courant. */
    public function test_d_id_de_la_creance_d_un_exercice_passe_impute_cette_creance_et_pas_celle_de_l_exercice_courant(): void
    {
        $this->assertSame(201, $this->payer($this->paiement(['taxe_operateur_id' => $this->cA2025->id, 'montant' => 900]))->status());

        $this->assertSolde($this->cA2025, 900.0, 39100.0);
        $this->assertSolde($this->cA2026, 0.0, 50000.0);
    }

    /** Exercice transmis sous une forme non strictement annuelle : jamais d'imputation sur un autre exercice. */
    public function test_d_exercice_au_format_trimestre_n_est_jamais_impute_sur_un_autre_exercice(): void
    {
        $res = $this->payer($this->paiement([
            'operateur_id' => $this->opA->id, 'selected_tax_type_id' => $this->patente->id, 'periode_fiscale' => '2025-T1', 'montant' => 800,
        ]));

        $this->assertContains($res->status(), [201, 422], $res->getContent());
        $paye2025 = $res->status() === 201 ? 800.0 : 0.0;
        $this->assertSolde($this->cA2025, $paye2025, 40000.0 - $paye2025, '2025');
        $this->assertSolde($this->cA2026, 0.0, 50000.0, '2026');
        $this->assertSame(4, TaxeOperateur::withTrashed()->count());
    }

    /**
     * BE-041 (proposée, a01 ; précision de contrat à arbitrer par 00/a03) — désignation CONTRADICTOIRE.
     *
     * Le contrat §3.9 refuse une créance « absente, introuvable ou ambiguë ». Le service refuse bien un
     * `operateur_id` qui contredit la créance, mais pas un `selected_tax_type_id` (id exact d'une AUTRE taxe)
     * ni un `periode_fiscale` (AUTRE exercice) qui la contredisent : `taxe_operateur_id` l'emporte en silence
     * et le paiement est enregistré avec `periode` = exercice transmis, différent de celui de la créance.
     *
     * Invariant vérifié dans tous les cas (il fait échouer le test s'il est rompu) : rien n'est imputé ailleurs
     * que sur la créance désignée par `taxe_operateur_id`, aucune créance créée. Le test reste INCOMPLET tant
     * que la contradiction est acceptée (201) ; il devient la preuve si un 422 est décidé.
     */
    public function test_be041_creance_designee_par_id_mais_taxe_ou_exercice_contradictoires(): void
    {
        $avant = $this->etat();
        $acceptes = [];

        foreach ([
            'autre taxe, sans créance (ODP)' => ['taxe_operateur_id' => $this->cA2026->id, 'operateur_id' => $this->opA->id, 'selected_tax_type_id' => $this->odp->id],
            'autre taxe (salubrité)' => ['taxe_operateur_id' => $this->cA2026->id, 'selected_tax_type_id' => $this->salubrite->id],
            'autre exercice (créance 2025, periode_fiscale 2026)' => ['taxe_operateur_id' => $this->cA2025->id, 'operateur_id' => $this->opA->uuid, 'selected_tax_type_id' => $this->patente->id, 'periode_fiscale' => '2026'],
        ] as $cas => $champs) {
            $res = $this->payer($this->paiement($champs + ['montant' => 100]));
            $this->assertContains($res->status(), [201, 422], "$cas → ".$res->getContent());
            if ($res->status() === 201) {
                $acceptes[] = $cas;
            }
        }

        // Jamais d'imputation ailleurs que sur la créance désignée par son id.
        $this->assertSame(4, TaxeOperateur::withTrashed()->count());
        $this->assertSame(0, TaxeOperateur::withTrashed()->where('taxe_id', $this->odp->id)->count());
        $this->assertSolde($this->cA2, 0.0, 12000.0);
        $this->assertSolde($this->cB, 0.0, 50000.0);
        $this->assertSame(
            PaiementTaxe::count(),
            PaiementTaxe::whereIn('taxe_operateur_id', [$this->cA2026->id, $this->cA2025->id])->count()
        );

        if ($acceptes !== []) {
            $periodes = PaiementTaxe::where('taxe_operateur_id', $this->cA2025->id)->pluck('periode')->all();
            $this->markTestIncomplete(
                'BE-041 : désignation contradictoire acceptée (201) pour : '.implode(' ; ', $acceptes)
                .'. Paiement(s) de la créance 2025 enregistré(s) avec periode = '.json_encode($periodes).'.'
            );
        }

        $this->assertRienEcrit($avant);
    }

    /**
     * SEC-029 (proposée, a03 + a01) — le contrôle de zone passe APRÈS trois contrôles qui renseignent sur une
     * créance hors périmètre : pour un agent hors zone, une créance soldée ou supprimée répond 422 (au lieu du
     * 403 d'une créance encaissable), et le rejeu d'un uuid de paiement d'une autre zone renvoie son reçu.
     *
     * Invariant vérifié dans tous les cas : rien n'est écrit. INCOMPLET tant que la réponse diffère du 403.
     */
    public function test_sec029_agent_hors_zone_reponse_uniforme_403(): void
    {
        [$agentB] = $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $this->qB]]);
        $soldee = $this->creance($this->opB, $this->salubrite, 2026, 12000);
        $soldee->update(['montant_paye' => 12000, 'reste_a_payer' => 0, 'statut' => TaxeStatut::SOLDE]);
        $supprimee = $this->creance($this->opB, $this->odp, 2026, 15000);
        $supprimee->delete();
        $p = $this->paiement(['taxe_operateur_id' => $this->cA2026->id, 'montant' => 500]);
        $this->assertSame(201, $this->payer($p)->status());
        $avant = $this->etat();

        $constats = [];
        $r = $this->payer($this->paiement(['taxe_operateur_id' => $soldee->id]));
        $constats['créance hors zone soldée'] = $r->status();
        $r = $this->payer($this->paiement(['taxe_operateur_id' => $supprimee->id]));
        $constats['créance hors zone supprimée'] = $r->status();
        $r = $this->payer($p, $agentB);
        $constats['rejeu par un agent d une autre zone'] = $r->status();
        $recuDivulgue = $r->json('data.numero_recu');

        $this->assertRienEcrit($avant, json_encode($constats));
        foreach ($constats as $cas => $statut) {
            $this->assertContains($statut, [200, 201, 403, 422], $cas);
        }

        $ecarts = array_filter($constats, fn ($statut) => $statut !== 403);
        if ($ecarts !== []) {
            $this->markTestIncomplete(
                'SEC-029 : réponse ≠ 403 pour un agent hors zone → '.json_encode($ecarts, JSON_UNESCAPED_UNICODE)
                .($recuDivulgue ? ' ; reçu d\'une autre zone renvoyé au rejeu ('.$recuDivulgue.')' : '')
            );
        }
    }

    // ─── (e) Lot mixte ───────────────────────────────────────────────────────

    public function test_e_lot_mixte_les_invalides_n_ecrivent_rien_les_valides_vont_a_la_bonne_creance_soldes_exacts(): void
    {
        $supprimee = $this->creance($this->opA2, $this->patente, 2026, 50000);
        $supprimee->delete();
        $creancesAvant = TaxeOperateur::withTrashed()->count();

        $okId = $this->paiement(['taxe_operateur_id' => $this->cA2026->id, 'montant' => 1000]);
        $okCouple = $this->paiement(['operateur_id' => $this->opA2->uuid, 'selected_tax_type_id' => $this->salubrite->id, 'montant' => 2500]);
        $okCouple2025 = $this->paiement(['operateur_id' => $this->opA->id, 'selected_tax_type_id' => $this->patente->id, 'periode_fiscale' => '2025', 'montant' => 700]);
        $okId2 = $this->paiement(['taxe_operateur_id' => $this->cA2026->id, 'operateur_id' => $this->opA->uuid, 'montant' => 250]);

        $koLibelle = $this->paiement(['taxe_operateur_id' => null, 'operateur_id' => $this->opA->uuid, 'selected_tax_type_id' => 'taxe_odp', 'montant' => 11]);
        $koHorsZone = $this->paiement(['taxe_operateur_id' => $this->cB->id, 'montant' => 12]);
        $koSupprimee = $this->paiement(['taxe_operateur_id' => $supprimee->id, 'montant' => 13]);
        $koAutreOp = $this->paiement(['taxe_operateur_id' => $this->cA2026->id, 'operateur_id' => $this->opA2->id, 'montant' => 14]);
        $koInconnue = $this->paiement(['taxe_operateur_id' => (string) Str::uuid(), 'operateur_id' => $this->opA->id, 'selected_tax_type_id' => $this->patente->id, 'montant' => 15]);
        $koExercice = $this->paiement(['operateur_id' => $this->opA2->id, 'selected_tax_type_id' => $this->salubrite->id, 'periode_fiscale' => '2025', 'montant' => 16]);
        $koSansCreance = $this->paiement(['operateur_id' => $this->opA->id, 'selected_tax_type_id' => $this->odp->id, 'montant' => 17]);
        $koRien = $this->paiement(['montant' => 18]);
        $koCode = $this->paiement(['taxe_operateur_id' => 0, 'operateur_id' => $this->opA->id, 'taxe_code' => 'PAT-COMM', 'taxe_nom' => 'TEST_Patente', 'montant' => 19]);

        $res = $this->sync([
            $koLibelle, $okId, $koHorsZone, $okCouple, $koSupprimee, $koAutreOp, $okCouple2025,
            $koInconnue, $koExercice, $okId2, $koSansCreance, $koRien, $koCode,
        ])->assertOk();

        // Un résultat par paiement, dans l'ordre du lot.
        $this->assertSame(
            [$okId['uuid'], $okCouple['uuid'], $okCouple2025['uuid'], $okId2['uuid']],
            array_column($res->json('data.synced'), 'uuid'),
            $res->getContent()
        );
        $attendus = [
            'libellé' => [$koLibelle, 'validation_failed'], 'hors zone' => [$koHorsZone, 'forbidden'],
            'supprimée' => [$koSupprimee, 'validation_failed'], 'autre opérateur' => [$koAutreOp, 'validation_failed'],
            'inconnue' => [$koInconnue, 'validation_failed'], 'exercice' => [$koExercice, 'validation_failed'],
            'sans créance' => [$koSansCreance, 'validation_failed'], 'rien' => [$koRien, 'validation_failed'],
            'code' => [$koCode, 'validation_failed'],
        ];
        $this->assertCount(count($attendus), $res->json('data.errors'), $res->getContent());
        foreach ($attendus as $cas => [$p, $code]) {
            $this->assertSame($code, $this->erreurDuLot($res, $p['uuid'])['code'], $cas);
            $this->assertSame(0, PaiementTaxe::withTrashed()->where('uuid', $p['uuid'])->count(), "$cas : aucun paiement");
        }

        // Chaque paiement valide est rattaché à SA créance, pour SON montant.
        $imputations = PaiementTaxe::orderBy('montant')->get()->map(fn ($p) => [$p->uuid, $p->taxe_operateur_id, (float) $p->montant])->all();
        $this->assertEqualsCanonicalizing([
            [$okId['uuid'], $this->cA2026->id, 1000.0],
            [$okId2['uuid'], $this->cA2026->id, 250.0],
            [$okCouple['uuid'], $this->cA2->id, 2500.0],
            [$okCouple2025['uuid'], $this->cA2025->id, 700.0],
        ], $imputations);

        // Soldes exacts, créance par créance.
        $this->assertSolde($this->cA2026, 1250.0, 48750.0, 'opA patente 2026');
        $this->assertSolde($this->cA2025, 700.0, 39300.0, 'opA patente 2025');
        $this->assertSolde($this->cA2, 2500.0, 9500.0, 'opA2 salubrité 2026');
        $this->assertSolde($this->cB, 0.0, 50000.0, 'opB hors zone');
        $this->assertSolde($supprimee, 0.0, 50000.0, 'supprimée');
        $this->assertSame(TaxeStatut::PARTIELLEMENT_PAYE, $this->cA2026->fresh()->statut);
        $this->assertSame(TaxeStatut::A_PAYER, $this->cB->fresh()->statut);

        // Aucune créance créée (ODP notamment), une trace par paiement accepté, aucune pour les refus.
        $this->assertSame($creancesAvant, TaxeOperateur::withTrashed()->count());
        $this->assertSame(0, TaxeOperateur::withTrashed()->where('taxe_id', $this->odp->id)->count());
        $this->assertSame(4, HistoriquePaiement::count());
        $this->assertSame(4, AuditLog::where('action', 'ENCAISSEMENT_TAXE_MOBILE')->count());
        $this->assertSame(4450.0, (float) PaiementTaxe::sum('montant'));
    }

    // ─── (f) Rejeu ───────────────────────────────────────────────────────────

    public function test_f_rejeu_d_un_uuid_accepte_pas_de_double_imputation_unitaire_puis_lot(): void
    {
        $p = $this->paiement(['taxe_operateur_id' => $this->cA2026->id, 'montant' => 4000]);

        $premier = $this->payer($p);
        $this->assertSame(201, $premier->status(), $premier->getContent());
        $apres = $this->etat();

        // Rejeu identique en unitaire, puis en lot (deux fois dans le même lot).
        $rejeu = $this->payer($p);
        $this->assertContains($rejeu->status(), [200, 201], $rejeu->getContent());
        $this->assertSame($premier->json('data.numero_recu'), $rejeu->json('data.numero_recu'));
        $lot = $this->sync([$p, $p])->assertOk();
        $this->assertSame([], $lot->json('data.errors'));
        $this->assertSame([$premier->json('data.numero_recu')], array_values(array_unique(array_column($lot->json('data.synced'), 'numero_recu'))));

        $this->assertRienEcrit($apres, 'rejeu');
        $this->assertSame(1, PaiementTaxe::withTrashed()->where('uuid', $p['uuid'])->count());
        $this->assertSolde($this->cA2026, 4000.0, 46000.0);
    }

    /**
     * Rejeu du même uuid avec un AUTRE contenu (autre créance, autre montant) : le contrat prévoit 409 conflict
     * (API-015, hors BE-002). Ce test ne vérifie que l'essentiel pour BE-002 : aucune seconde imputation, ni sur
     * la créance d'origine, ni sur celle nouvellement désignée.
     */
    public function test_f_rejeu_du_meme_uuid_avec_une_autre_creance_ou_un_autre_montant_n_impute_rien_de_plus(): void
    {
        $p = $this->paiement(['taxe_operateur_id' => $this->cA2026->id, 'montant' => 4000]);
        $this->assertSame(201, $this->payer($p)->status());
        $apres = $this->etat();

        $this->payer(array_merge($p, ['montant' => 9000]));
        $this->payer(array_merge($p, ['taxe_operateur_id' => $this->cA2025->id]));
        $this->payer(['uuid' => $p['uuid'], 'montant' => 500, 'mode_paiement' => 'Espèces', 'operateur_id' => $this->opA2->id, 'selected_tax_type_id' => $this->salubrite->id]);
        $this->sync([
            array_merge($p, ['taxe_operateur_id' => $this->cA2->id, 'montant' => 600]),
            array_merge($p, ['taxe_operateur_id' => null, 'operateur_id' => $this->opA->id, 'selected_tax_type_id' => 'taxe_odp']),
        ])->assertOk();

        $this->assertRienEcrit($apres, 'rejeu à contenu différent');
        $this->assertSolde($this->cA2026, 4000.0, 46000.0);
        $this->assertSolde($this->cA2025, 0.0, 40000.0);
        $this->assertSolde($this->cA2, 0.0, 12000.0);
    }

    /** Un paiement REFUSÉ puis rejoué reste refusé, et le même uuid corrigé (créance exacte) est accepté une fois. */
    public function test_f_uuid_refuse_puis_corrige_est_accepte_une_seule_fois(): void
    {
        $p = $this->paiement(['taxe_operateur_id' => null, 'operateur_id' => $this->opA->uuid, 'selected_tax_type_id' => 'taxe_odp', 'montant' => 3000]);
        $avant = $this->etat();

        $this->assert422Creance($this->payer($p));
        $this->assert422Creance($this->payer($p));
        $this->assertRienEcrit($avant);

        $corrige = array_merge($p, ['taxe_operateur_id' => $this->cA2026->id]);
        $this->assertSame(201, $this->payer($corrige)->status());
        $this->sync([$corrige])->assertOk();

        $this->assertSame(1, PaiementTaxe::withTrashed()->where('uuid', $p['uuid'])->count());
        $this->assertSolde($this->cA2026, 3000.0, 47000.0);
        $this->assertSame(0, TaxeOperateur::withTrashed()->where('taxe_id', $this->odp->id)->count());
    }

    // ─── (g) Valeurs limites de `taxe_operateur_id` ──────────────────────────

    public static function valeursLimites(): array
    {
        return [
            'entier 0' => [0],
            'chaîne vide' => [''],
            'chaîne "0"' => ['0'],
            'null' => [null],
            'false' => [false],
            'true' => [true],
            'entier 1' => [1],
            'entier négatif' => [-1],
            'flottant 0.0' => [0.0],
            'chaîne "1"' => ['1'],
            'espace' => [' '],
            'chaîne "null"' => ['null'],
            'chaîne "undefined"' => ['undefined'],
            'chaîne "NaN"' => ['NaN'],
            'libellé taxe_odp' => ['taxe_odp'],
            'code de taxe' => ['PAT-COMM'],
            'nom de taxe' => ['TEST_Patente'],
            'joker SQL' => ['%'],
            'uuid inconnu' => ['11111111-2222-4333-8444-555555555555'],
            'tableau vide' => [[]],
            'tableau' => [['x']],
            'objet' => [['id' => 'x']],
            'préfixe numérique d une créance (entier)' => [7],
            'préfixe numérique d une créance (chaîne)' => ['7'],
            'id de la taxe' => ['@taxe'],
            'id de l opérateur' => ['@operateur'],
            'uuid de l opérateur' => ['@operateur_uuid'],
        ];
    }

    /**
     * Aucune de ces valeurs ne désigne une créance. Avec ou sans `operateur_id`, avec libellé/code/nom à la place
     * de l'id de taxe : jamais d'imputation devinée (ni sur une créance existante de l'opérateur, ni sur la
     * première taxe active ODP), en unitaire comme en lot.
     */
    #[DataProvider('valeursLimites')]
    public function test_g_valeur_limite_de_taxe_operateur_id_jamais_d_imputation_devinee(mixed $valeur): void
    {
        // Créance de l'opérateur dont l'id commence par un chiffre : en comparaison numérique (MySQL/MariaDB,
        // liaison d'un entier sur une colonne texte), « 7 » vaudrait « 7xxxxxxx-… ».
        $this->creance($this->opA, $this->salubrite, 2026, 12000, '7'.substr((string) Str::uuid(), 1));
        $valeur = match ($valeur) {
            '@taxe' => $this->patente->id,
            '@operateur' => $this->opA->id,
            '@operateur_uuid' => $this->opA->uuid,
            default => $valeur,
        };
        $avant = $this->etat();

        $corps = [
            'seule' => ['taxe_operateur_id' => $valeur],
            'avec opérateur' => ['taxe_operateur_id' => $valeur, 'operateur_id' => $this->opA->id],
            'avec opérateur et libellé' => ['taxe_operateur_id' => $valeur, 'operateur_id' => $this->opA->uuid, 'selected_tax_type_id' => 'taxe_odp'],
            'avec opérateur, code et nom' => ['taxe_operateur_id' => $valeur, 'operateur_id' => $this->opA->id, 'taxe_code' => 'PAT-COMM', 'taxe_nom' => 'TEST_Patente', 'selected_tax_type_id' => 'patente'],
        ];

        foreach ($corps as $cas => $champs) {
            foreach ([$this->agentUser, $this->admin] as $acteur) {
                $role = $acteur->is($this->admin) ? 'admin' : 'agent';
                $res = $this->payer($this->paiement($champs), $acteur);
                $this->assert422Creance($res, "$cas ($role)");
            }
            $p = $this->paiement($champs);
            $lot = $this->sync([$p]);
            $this->assertSame(200, $lot->status(), "$cas (lot) → ".$lot->getContent());
            $lot->assertJsonCount(0, 'data.synced');
            $this->assertSame('validation_failed', $this->erreurDuLot($lot, $p['uuid'])['code'], "$cas (lot)");
        }

        $this->assertRienEcrit($avant);
    }

    /**
     * Seules les valeurs « vides » (null, '', 0, '0') laissent la main au couple exact ; toute autre valeur de
     * `taxe_operateur_id` introuvable est refusée même si le couple désigne une créance valide.
     */
    public function test_g_valeur_non_vide_introuvable_ne_se_replie_pas_sur_un_couple_valide(): void
    {
        $avant = $this->etat();

        // (Une chaîne d'espaces n'est pas dans la liste : les middlewares TrimStrings et
        // ConvertEmptyStringsToNull de Laravel la ramènent à null avant le service, donc à une valeur « vide ».)
        foreach ([1, '1', true, -1, 0.5, 'taxe_odp', 'null', $this->patente->id, $this->opA->id, (string) Str::uuid(), ['x']] as $valeur) {
            $this->assert422Creance($this->payer($this->paiement([
                'taxe_operateur_id' => $valeur, 'operateur_id' => $this->opA->id, 'selected_tax_type_id' => $this->patente->id,
            ])), json_encode($valeur));
        }

        $this->assertRienEcrit($avant);
    }

    /** `selected_tax_type_id` : seul l'id exact de la taxe désigne la créance (ni uuid, ni code, ni nom, ni casse). */
    public function test_g_selected_tax_type_id_seul_l_id_exact_designe_la_taxe(): void
    {
        $avant = $this->etat();

        foreach ([
            $this->patente->uuid, 'PAT-COMM', 'pat-comm', 'TEST_Patente', 'Patente', 'patente', 'taxe_patente', '%', '0', '1',
            substr($this->patente->id, 0, 8), $this->patente->id.' x', $this->cA2026->id, $this->opA->id,
        ] as $valeur) {
            $this->assert422Creance($this->payer($this->paiement([
                'operateur_id' => $this->opA->id, 'selected_tax_type_id' => $valeur,
            ])), 'selected_tax_type_id='.$valeur);
        }

        $this->assertRienEcrit($avant);
    }

    // ─── (h) Aucun autre chemin ne recrée le repli au paiement ───────────────

    /** Opérateur sans aucune créance : le paiement ne lui en crée pas, quelle que soit la désignation. */
    public function test_h_operateur_sans_creance_le_paiement_ne_cree_aucune_creance(): void
    {
        $nu = $this->operateur('TEST_Op_sans_creance', $this->qA);
        $avant = $this->etat();

        foreach ([
            ['operateur_id' => $nu->id],
            ['operateur_id' => $nu->uuid, 'selected_tax_type_id' => 'taxe_odp'],
            ['operateur_id' => $nu->id, 'selected_tax_type_id' => $this->odp->id],
            ['operateur_id' => $nu->id, 'selected_tax_type_id' => $this->patente->id],      // taxe « de base », applicable à tous
            ['operateur_id' => $nu->id, 'selected_tax_type_id' => $this->salubrite->id, 'periode_fiscale' => '2026'],
            ['operateur_id' => $nu->id, 'taxe_code' => 'PAT-COMM'],
            ['taxe_operateur_id' => 0, 'operateur_id' => $nu->id, 'taxe_nom' => 'TEST_Patente'],
        ] as $champs) {
            $this->assert422Creance($this->payer($this->paiement($champs)), json_encode($champs));
            $this->assert422Creance($this->payer($this->paiement($champs), $this->admin), 'admin '.json_encode($champs));
            $p = $this->paiement($champs);
            $this->assertSame('validation_failed', $this->erreurDuLot($this->sync([$p])->assertOk(), $p['uuid'])['code']);
        }

        $this->assertRienEcrit($avant);
        $this->assertSame(0, TaxeOperateur::withTrashed()->where('operateur_id', $nu->id)->count());
    }

    /**
     * Garde statique : le service de paiement mobile ne contient plus aucun des mécanismes du repli
     * (recherche floue, première taxe active, affectation ou création de créance).
     */
    public function test_h_le_service_de_paiement_mobile_ne_contient_plus_de_mecanisme_de_repli(): void
    {
        $source = file_get_contents(app_path('Services/TaxPaymentService.php'));
        // Commentaires retirés : seuls les appels réels comptent.
        $code = implode('', array_map(
            fn ($t) => is_array($t) ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $t[1]) : $t,
            token_get_all($source)
        ));

        foreach (['actif()', 'assignTaxToOperateur', 'autoAssignTaxesForOperateur', 'createAssessment', 'firstOrCreate', 'updateOrCreate', "'like'", '"like"', 'LIKE', 'TaxeOperateur::create', 'taxe_code', 'taxe_nom'] as $motif) {
            $this->assertStringNotContainsString($motif, $code, "TaxPaymentService ne doit plus contenir « $motif »");
        }
    }
}
