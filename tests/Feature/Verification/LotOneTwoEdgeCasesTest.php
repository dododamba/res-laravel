<?php

namespace Tests\Feature\Verification;

use App\Models\Affectation;
use App\Models\Operateur;
use App\Models\Parameters\BesoinPrioritaire;
use App\Models\Recensement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Sync\Concerns\SyncFixtures;
use Tests\TestCase;

/**
 * Vérification indépendante a11 (V3, Lot 1-2) : cas limites NON couverts par les auteurs des correctifs.
 * Chaque test cite l'anomalie vérifiée. Données préfixées TEST_, base SQLite de test (RefreshDatabase).
 */
class LotOneTwoEdgeCasesTest extends TestCase
{
    use RefreshDatabase, SyncFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSyncFixtures();
    }

    /** SEC-004 × BE-032 : une affectation qui ne commence que demain n'ouvre pas encore l'écriture /sync. */
    public function test_sec004_affectation_a_date_de_debut_future_refusee_par_sync(): void
    {
        [$futur] = $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $this->q, 'carre' => $this->c]]);
        Affectation::query()->where('agent_id', $futur->agent->id)->update(['date_debut' => now()->addDay()]);
        $m = $this->menagePayload();

        $res = $this->syncPush($futur, ['menages' => [$m]])->assertOk();

        $r = $this->resultFor($res, $m['uuid']);
        $this->assertSame('rejected', $r['status'], json_encode($r));
        $this->assertSame('out_of_scope', $r['reason']);
        $this->assertSame(0, DB::table('recensements')->where('id', $m['uuid'])->count());
    }

    /** SYNC-001 / SYNC-013 : uuid absent ou mal formé → refus explicite de CETTE fiche, les autres passent. */
    public function test_sync001_uuid_absent_ou_invalide_refuse_explicitement_sans_bloquer_le_lot(): void
    {
        $ok = $this->menagePayload();
        $sansUuid = $this->menagePayload();
        unset($sansUuid['uuid']);
        $invalide = $this->menagePayload(['uuid' => 'TEST_pas-un-uuid']);

        $res = $this->syncPush($this->agentUser, ['menages' => [$sansUuid, $ok, $invalide]])->assertOk();

        $this->assertContains($this->resultFor($res, $ok['uuid'])['status'], ['accepted', 'incomplete']);
        $rInvalide = $this->resultFor($res, 'TEST_pas-un-uuid');
        $this->assertSame(['rejected', 'validation'], [$rInvalide['status'], $rInvalide['reason']]);
        $rSans = $this->resultFor($res, null);
        $this->assertSame(['rejected', 'validation'], [$rSans['status'], $rSans['reason']]);
        $this->assertArrayHasKey('uuid', $rSans['errors']);
        $this->assertCount(3, $res->json('data.results'), 'un résultat par fiche envoyée');
        $this->assertSame(1, Recensement::withoutGlobalScopes()->count());
    }

    /** SYNC-013 : opérateur sans la clé raisonSociale → plus d'exception « Undefined array key » (server_error). */
    public function test_sync013_operateur_sans_cle_raison_sociale_traite_sans_erreur_technique(): void
    {
        $o = $this->operateurPayload();
        $this->assertArrayNotHasKey('raisonSociale', $o);

        $res = $this->syncPush($this->agentUser, ['operateurs' => [$o]])->assertOk();

        $r = $this->resultFor($res, $o['uuid']);
        $this->assertNotSame('server_error', $r['reason'], json_encode($r));
        $this->assertContains($r['status'], ['accepted', 'incomplete'], json_encode($r));
        $this->assertNotNull(Operateur::withoutGlobalScopes()->find($o['uuid']));
    }

    /**
     * SYNC-005 : une fiche refusée (validation) puis corrigée est acceptée (aucune empreinte « empoisonnée »),
     * puis le renvoi identique de la version corrigée n'écrit rien (version inchangée, pas d'historique en plus).
     */
    public function test_sync005_fiche_refusee_puis_corrigee_acceptee_puis_rejeu_sans_ecriture(): void
    {
        $o = $this->operateurPayload(['categorieId' => (string) Str::uuid()]); // référentiel inexistant

        $r1 = $this->resultFor($this->syncPush($this->agentUser, ['operateurs' => [$o]])->assertOk(), $o['uuid']);
        $this->assertSame(['rejected', 'validation'], [$r1['status'], $r1['reason']], json_encode($r1));
        $this->assertNull(Operateur::withoutGlobalScopes()->find($o['uuid']));

        unset($o['categorieId']);
        $r2 = $this->resultFor($this->syncPush($this->agentUser, ['operateurs' => [$o]])->assertOk(), $o['uuid']);
        $this->assertContains($r2['status'], ['accepted', 'incomplete'], json_encode($r2));
        $v = Operateur::withoutGlobalScopes()->find($o['uuid'])->version;
        $hist = DB::table('historique_operateurs')->where('operateur_id', $o['uuid'])->count();
        $creances = DB::table('taxe_operateurs')->where('operateur_id', $o['uuid'])->count();

        $r3 = $this->resultFor($this->syncPush($this->agentUser, ['operateurs' => [$o]])->assertOk(), $o['uuid']);
        $this->assertSame($r2['status'], $r3['status']);
        $this->assertSame($v, Operateur::withoutGlobalScopes()->find($o['uuid'])->version, 'rejeu : version inchangée');
        $this->assertSame($hist, DB::table('historique_operateurs')->where('operateur_id', $o['uuid'])->count());
        $this->assertSame($creances, DB::table('taxe_operateurs')->where('operateur_id', $o['uuid'])->count());
    }

    /** SYNC-004 / DB-004 : la version serveur ne peut pas être imposée par le client. */
    public function test_sync004_version_et_enqueteur_envoyes_par_le_client_ignores(): void
    {
        [$autre] = $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $this->q, 'carre' => $this->c]]);
        $m = $this->menagePayload(['version' => 999, 'enqueteur_id' => $autre->agent->id, 'enqueteurId' => $autre->agent->id, 'statut' => 'valide']);

        $this->syncPush($this->agentUser, ['menages' => [$m]])->assertOk();

        $rec = Recensement::withoutGlobalScopes()->find($m['uuid']);
        $this->assertSame(1, (int) $rec->version);
        $this->assertSame($this->agentUser->agent->id, $rec->enqueteur_id);
        $this->assertNotSame('valide', is_object($rec->statut) ? $rec->statut->value : $rec->statut);
    }

    /** BE-006 : un second POST /recensements avec le même uuid ne doit ni planter (500) ni dupliquer. */
    public function test_be006_meme_uuid_poste_deux_fois_pas_d_erreur_500_ni_doublon(): void
    {
        $admin = $this->makeUser('ROLE_ADMIN');
        $besoin = BesoinPrioritaire::create(['nom' => 'TEST_Besoin_a11', 'code' => 'TEST-B-A11']);
        $uuid = (string) Str::uuid();
        $payload = [
            'uuid' => $uuid, 'chefNom' => 'TEST_Nom', 'chefPrenom' => 'TEST_Prenom', 'chefSexe' => 'M', 'chefAge' => 40,
            'chefTelephone' => '660000099', 'quartier_id' => $this->q->id, 'carre_id' => $this->c->id,
            'numeroPorte' => 'TEST-A11', 'adresse' => 'TEST_Rue A11',
            'nombrePersonnes' => 2, 'nombreHommes' => 1, 'nombreFemmes' => 1, 'nombreEnfants' => 0,
            'nombreJeunes' => 0, 'nombreHandicapes' => 0, 'instructionAucun' => 0, 'instructionPrimaire' => 1,
            'instructionSecondaire' => 1, 'instructionSuperieur' => 0, 'priorites' => [$besoin->id],
        ];

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/recensements', $payload)->assertStatus(201);
        $second = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/recensements', array_merge($payload, ['telephone' => '660000098', 'chefTelephone' => '660000098']));

        $this->assertNotSame(500, $second->status(), 'second envoi du même uuid : '.$second->getContent());
        $this->assertSame(1, DB::table('recensements')->where('id', $uuid)->count());
    }
}
