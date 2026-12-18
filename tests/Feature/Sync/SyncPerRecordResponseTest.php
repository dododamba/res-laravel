<?php

namespace Tests\Feature\Sync;

use App\Models\Maison;
use App\Models\Parameters\Carre;
use App\Models\Recensement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Sync\Concerns\SyncFixtures;
use Tests\TestCase;

/**
 * SYNC-001 / BE-005 / SYNC-013 / SEC-004 — POST /sync répond fiche par fiche (contrat gelé §3.6),
 * une fiche en échec n'empêche jamais l'enregistrement des autres.
 */
class SyncPerRecordResponseTest extends TestCase
{
    use RefreshDatabase, SyncFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSyncFixtures();
    }

    public function test_corps_sans_liste_422_dans_l_enveloppe_unique(): void
    {
        $this->syncPush($this->agentUser, ['foo' => 1])->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonPath('success', false)
            ->assertJsonStructure(['errors' => ['menages']]);

        $this->syncPush($this->agentUser, ['menages' => 'pas une liste'])->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed');
    }

    public function test_reponse_200_structure_du_contrat(): void
    {
        $m = $this->menagePayload();

        $res = $this->syncPush($this->agentUser, ['menages' => [$m], 'habitats' => [], 'operateurs' => []])
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('message', 'Synchronisation traitée.')
            ->assertJsonStructure(['data' => [
                'results' => [['type', 'uuid', 'status', 'reason', 'message', 'errors', 'missing_fields', 'server_status', 'previous_status', 'server_updated_at']],
                'summary' => ['accepted', 'incomplete', 'rejected', 'conflict'],
                'recensements', 'maisons', 'operateurs',
            ]]);

        $r = $this->resultFor($res, $m['uuid']);
        $this->assertSame('menage', $r['type']);
        $this->assertContains($r['status'], ['accepted', 'incomplete']);
        $this->assertNull($r['reason']);
        $this->assertSame('soumis', $r['server_status']);
        $this->assertNotNull($r['server_updated_at']);
        $this->assertSame([$m['uuid']], $res->json('data.recensements'));
        $this->assertNotNull(Recensement::withoutGlobalScopes()->find($m['uuid']));
    }

    public function test_lot_mixte_chaque_fiche_a_son_resultat_et_les_bonnes_passent(): void
    {
        $autreQ = $this->quartier('SYNC_AUTRE');
        $autreC = $this->carre($autreQ, 'SYNC_AUTRE_C');

        $ok = $this->menagePayload();
        $horsZone = $this->menagePayload(['quartierId' => $autreQ->id, 'carreId' => $autreC->id]);
        $sansCarre = $this->menagePayload(['carreId' => null]);
        $sansUuid = $this->menagePayload(['uuid' => null]);
        $uuidInvalide = $this->menagePayload(['uuid' => 'pas-un-uuid']);
        $okHabitat = $this->habitatPayload();

        $res = $this->syncPush($this->agentUser, [
            'menages' => [$ok, $horsZone, $sansCarre, $sansUuid, $uuidInvalide, 'texte'],
            'habitats' => [$okHabitat],
        ])->assertOk();

        $this->assertContains($this->resultFor($res, $ok['uuid'])['status'], ['accepted', 'incomplete']);
        $this->assertContains($this->resultFor($res, $okHabitat['uuid'])['status'], ['accepted', 'incomplete']);

        $r = $this->resultFor($res, $horsZone['uuid']);
        $this->assertSame(['rejected', 'out_of_scope'], [$r['status'], $r['reason']]);

        $r = $this->resultFor($res, $sansCarre['uuid']);
        $this->assertSame(['rejected', 'validation'], [$r['status'], $r['reason']]);
        $this->assertStringContainsString('indiquez le carré', $r['message']);

        $r = $this->resultFor($res, 'pas-un-uuid');
        $this->assertSame(['rejected', 'validation'], [$r['status'], $r['reason']]);
        $this->assertArrayHasKey('uuid', $r['errors']);

        $nulls = array_values(array_filter($res->json('data.results'), fn ($x) => $x['uuid'] === null));
        $this->assertCount(2, $nulls, 'fiche sans uuid + fiche illisible : refus explicites (SYNC-013)');
        foreach ($nulls as $x) {
            $this->assertSame(['rejected', 'validation'], [$x['status'], $x['reason']]);
        }

        $this->assertSame(2, $res->json('data.summary.accepted') + $res->json('data.summary.incomplete'));
        $this->assertSame(5, $res->json('data.summary.rejected'));
        $this->assertSame([$ok['uuid']], $res->json('data.recensements'));
        $this->assertSame([$okHabitat['uuid']], $res->json('data.maisons'));
        $this->assertSame(1, Recensement::withoutGlobalScopes()->count());
    }

    public function test_erreur_technique_sur_une_fiche_isolee_message_generique(): void
    {
        Maison::saving(function (Maison $m) {
            if ($m->numero_porte === 'TEST_BOOM') {
                throw new \RuntimeException('SQLSTATE[HY000] secret interne /var/www');
            }
        });
        Recensement::saving(function (Recensement $r) {
            if ($r->adresse === 'TEST_TYPEERROR') {
                throw new \TypeError('Argument #1 must be of type string, array given');
            }
        });

        $boom = $this->habitatPayload(['numeroPorte' => 'TEST_BOOM']);
        $okHabitat = $this->habitatPayload();
        $typeError = $this->menagePayload(['adresse' => 'TEST_TYPEERROR']);
        $okMenage = $this->menagePayload();

        $res = $this->syncPush($this->agentUser, ['menages' => [$typeError, $okMenage], 'habitats' => [$boom, $okHabitat]])->assertOk();

        foreach ([$boom['uuid'], $typeError['uuid']] as $uuid) {
            $r = $this->resultFor($res, $uuid);
            $this->assertSame(['rejected', 'server_error'], [$r['status'], $r['reason']]);
            $this->assertStringNotContainsString('SQLSTATE', $r['message']);
            $this->assertStringNotContainsString('array given', $r['message']);
        }
        $this->assertNull(Maison::withoutGlobalScopes()->find($boom['uuid']));
        $this->assertNull(Recensement::withoutGlobalScopes()->find($typeError['uuid']));
        $this->assertNotNull(Maison::withoutGlobalScopes()->find($okHabitat['uuid']));
        $this->assertNotNull(Recensement::withoutGlobalScopes()->find($okMenage['uuid']));
    }

    public function test_mapping_de_la_brique_d_autorisation(): void
    {
        // Rôle en lecture seule → rejected / forbidden_role.
        [$chef] = $this->fieldAgent('ROLE_CHEF_CARRE', [['quartier' => $this->q, 'carre' => $this->c]]);
        $m = $this->menagePayload();
        $r = $this->resultFor($this->syncPush($chef, ['menages' => [$m]])->assertOk(), $m['uuid']);
        $this->assertSame(['rejected', 'forbidden_role'], [$r['status'], $r['reason']]);

        // Fiche d'un autre enquêteur de la même zone → conflict / owned_by_other_agent, fiche intacte.
        [$collegue] = $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $this->q, 'carre' => $this->c]]);
        $mine = $this->menagePayload(['adresse' => 'TEST_Original']);
        $this->syncPush($this->agentUser, ['menages' => [$mine]])->assertOk();
        $r = $this->resultFor($this->syncPush($collegue, ['menages' => [array_merge($mine, ['adresse' => 'TEST_Pirate'])]]), $mine['uuid']);
        $this->assertSame(['conflict', 'owned_by_other_agent'], [$r['status'], $r['reason']]);
        $this->assertSame('TEST_Original', Recensement::withoutGlobalScopes()->find($mine['uuid'])->adresse);

        // Carré inconnu → rejected / validation.
        $m = $this->menagePayload(['carreId' => (string) Str::uuid()]);
        $r = $this->resultFor($this->syncPush($this->agentUser, ['menages' => [$m]]), $m['uuid']);
        $this->assertSame(['rejected', 'validation'], [$r['status'], $r['reason']]);

        // Carré d'un autre quartier → rejected / validation.
        $autreQ = $this->quartier('SYNC_Q2');
        $m = $this->menagePayload(['quartierId' => $autreQ->id]);
        $r = $this->resultFor($this->syncPush($this->agentUser, ['menages' => [$m]]), $m['uuid']);
        $this->assertSame(['rejected', 'validation'], [$r['status'], $r['reason']]);
        $this->assertSame(0, Carre::where('quartier_id', $autreQ->id)->count());
    }

    public function test_sans_jeton_401(): void
    {
        $this->postJson('/api/v1/sync', ['menages' => []])->assertStatus(401)->assertJsonPath('code', 'unauthenticated');
    }
}
