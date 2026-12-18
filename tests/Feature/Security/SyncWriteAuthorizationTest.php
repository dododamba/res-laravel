<?php

namespace Tests\Feature\Security;

use App\Models\Maison;
use App\Models\Operateur;
use App\Models\Parameters\Carre;
use App\Models\Parameters\Quartier;
use App\Models\Recensement;
use App\Models\User;
use App\Services\Authorization\RecordWriteAuthorization;
use App\Services\Authorization\WriteDecision;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Security\Concerns\CreatesFieldAgents;
use Tests\TestCase;

/**
 * SEC-004 — contrôle d'écriture des fiches terrain (brique RecordWriteAuthorization, appelée par
 * SyncPushService pour chaque fiche). QA-005 (a11, V3 Lot 1-2) : réaligné sur le contrat gelé §3.6
 * (réponse 200, data.results[] avec status/reason/message par fiche, plus de 207 ni de errors[] texte) ;
 * chaque refus vérifie en plus qu'aucune ligne n'est écrite (fiche, membres, besoins, historique,
 * créances, médias) ou que la fiche existante est strictement inchangée. Deux agents TEST_ à périmètres distincts :
 *  - A : affecté au CARRÉ C1 du quartier Q1 (granularité carré, BE-015) ;
 *  - B : affecté au QUARTIER Q2 entier.
 * Tests par HTTP (BE-017 : le scope global est coupé en console).
 */
class SyncWriteAuthorizationTest extends TestCase
{
    use CreatesFieldAgents, RefreshDatabase;

    private Quartier $q1;

    private Quartier $q2;

    private Carre $c1;

    private Carre $c1bis;

    private Carre $c2;

    private User $userA;

    private User $userB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->q1 = $this->quartier('Q1');
        $this->q2 = $this->quartier('Q2');
        $this->c1 = $this->carre($this->q1, 'C1');
        $this->c1bis = $this->carre($this->q1, 'C1bis');
        $this->c2 = $this->carre($this->q2, 'C2');

        [$this->userA] = $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $this->q1, 'carre' => $this->c1]]);
        [$this->userB] = $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $this->q2]]);
    }

    private function menage(?Quartier $q, ?Carre $c, array $extra = []): array
    {
        return array_merge([
            'uuid' => (string) Str::uuid(),
            'chefNom' => 'TEST_Chef',
            'telephonePrincipal' => '06'.random_int(10000000, 99999999),
            'adresse' => 'TEST_Rue '.Str::random(6),
            'quartierId' => $q?->id,
            'carreId' => $c?->id,
        ], $extra);
    }

    private function push(User $user, array $body)
    {
        $this->resetAuth();

        return $this->actingAs($user, 'sanctum')->postJson('/api/v1/sync', $body);
    }

    /**
     * QA-005 (a11, V3 Lot 1-2) : contrat gelé §3.6 — toujours 200, résultat fiche par fiche.
     * Renvoie le résultat de la fiche `$uuid` dans data.results (échec si absent).
     */
    private function resultFor(TestResponse $res, string $uuid): array
    {
        $found = array_values(array_filter($res->json('data.results') ?? [], fn ($r) => ($r['uuid'] ?? null) === $uuid));
        $this->assertCount(1, $found, "un et un seul résultat attendu pour $uuid : ".json_encode($res->json('data.results')));

        return $found[0];
    }

    /** La fiche `$uuid` est refusée avec le statut/motif attendus et un message contenant `$fragment`. */
    private function assertDenied(TestResponse $res, string $uuid, string $status, string $reason, string $fragment): array
    {
        $r = $this->resultFor($res, $uuid);
        $this->assertSame($status, $r['status'], json_encode($r));
        $this->assertSame($reason, $r['reason'], json_encode($r));
        $this->assertStringContainsString($fragment, (string) $r['message']);
        $this->assertNull($r['server_status'], 'une fiche refusée n\'a pas de statut serveur');
        foreach (['recensements', 'maisons', 'operateurs'] as $compat) {
            $this->assertNotContains($uuid, $res->json("data.$compat") ?? [], "$uuid ne doit pas être confirmée ($compat)");
        }

        return $r;
    }

    /**
     * Aucune ligne écrite en base pour une fiche refusée (lecture brute, sans scope global ni filtre
     * d'archivage) : fiche, membres, besoins, historique, créances, médias.
     */
    private function assertNothingWritten(string $uuid): void
    {
        $this->assertSame(0, DB::table('recensements')->where('id', $uuid)->count(), "recensements $uuid");
        $this->assertSame(0, DB::table('maisons')->where('id', $uuid)->count(), "maisons $uuid");
        $this->assertSame(0, DB::table('operateurs')->where('id', $uuid)->count(), "operateurs $uuid");
        $this->assertSame(0, DB::table('membres_menage')->where('recensement_id', $uuid)->count(), "membres $uuid");
        $this->assertSame(0, DB::table('recensement_besoin_prioritaire')->where('recensement_id', $uuid)->count(), "besoins $uuid");
        $this->assertSame(0, DB::table('historique_recensements')->where('recensement_id', $uuid)->count(), "historique ménage $uuid");
        $this->assertSame(0, DB::table('historique_maisons')->where('maison_id', $uuid)->count(), "historique habitat $uuid");
        $this->assertSame(0, DB::table('historique_operateurs')->where('operateur_id', $uuid)->count(), "historique opérateur $uuid");
        $this->assertSame(0, DB::table('taxe_operateurs')->where('operateur_id', $uuid)->count(), "créances $uuid");
        $this->assertSame(0, DB::table('media')->where('model_id', $uuid)->count(), "médias $uuid");
    }

    /** Instantané brut d'une fiche existante (pour prouver qu'un refus ne la modifie pas). */
    private function rawRow(string $table, string $uuid): array
    {
        $row = (array) DB::table($table)->where('id', $uuid)->first();
        $this->assertNotSame([], $row, "$table $uuid doit exister");

        return $row;
    }

    public function test_agent_ecrit_dans_son_carre(): void
    {
        $m = $this->menage($this->q1, $this->c1);

        $res = $this->push($this->userA, ['menages' => [$m]])->assertOk()->assertJsonPath('data.recensements.0', $m['uuid']);
        $this->assertContains($this->resultFor($res, $m['uuid'])['status'], ['accepted', 'incomplete']);
        $this->assertSame($this->userA->agent->id, Recensement::withoutGlobalScopes()->find($m['uuid'])->enqueteur_id);
    }

    public function test_affectation_au_carre_n_ouvre_pas_les_autres_carres_du_quartier(): void
    {
        $m = $this->menage($this->q1, $this->c1bis);

        // Ancien : 207 + data.recensements vide. Nouveau (§3.6) : 200 + rejected/out_of_scope.
        $res = $this->push($this->userA, ['menages' => [$m]])->assertOk()->assertJsonCount(0, 'data.recensements');
        $this->assertDenied($res, $m['uuid'], 'rejected', 'out_of_scope', "n'est pas dans votre zone");
        $res->assertJsonPath('data.summary.rejected', 1);
        $this->assertNothingWritten($m['uuid']);
    }

    public function test_affectation_au_quartier_ouvre_ses_carres(): void
    {
        $m = $this->menage($this->q2, $this->c2);

        $res = $this->push($this->userB, ['menages' => [$m]])->assertOk();
        $this->assertContains($this->resultFor($res, $m['uuid'])['status'], ['accepted', 'incomplete']);
        $this->assertNotNull(Recensement::withoutGlobalScopes()->find($m['uuid']));
    }

    public function test_fiche_hors_zone_refusee_les_autres_fiches_du_lot_acceptees(): void
    {
        $ok = $this->menage($this->q1, $this->c1);
        $ko = $this->menage($this->q2, $this->c2);

        $res = $this->push($this->userA, ['menages' => [$ok, $ko]])->assertOk();
        $res->assertJsonPath('data.recensements', [$ok['uuid']]);
        $this->assertContains($this->resultFor($res, $ok['uuid'])['status'], ['accepted', 'incomplete']);
        $this->assertDenied($res, $ko['uuid'], 'rejected', 'out_of_scope', "n'est pas dans votre zone");
        $this->assertNotNull(Recensement::withoutGlobalScopes()->find($ok['uuid']));
        $this->assertNothingWritten($ko['uuid']);
    }

    public function test_quartier_obligatoire_et_carre_exige_de_l_agent_limite_a_un_carre(): void
    {
        // FORM-001 (révise DEC-041) : le carré est facultatif, sauf pour userA, affecté au seul carré C1.
        $sansCarre = $this->menage($this->q1, null);
        $sansRien = $this->menage(null, null);

        $res = $this->push($this->userA, ['menages' => [$sansCarre, $sansRien]])->assertOk();
        $res->assertJsonCount(0, 'data.recensements');
        $r1 = $this->assertDenied($res, $sansCarre['uuid'], 'rejected', 'validation', 'indiquez le carré');
        $this->assertArrayHasKey('carre_id', $r1['errors']);
        $this->assertArrayNotHasKey('quartier_id', $r1['errors']);
        $r2 = $this->assertDenied($res, $sansRien['uuid'], 'rejected', 'validation', 'quartier est obligatoire');
        $this->assertArrayNotHasKey('carre_id', $r2['errors']);
        $this->assertArrayHasKey('quartier_id', $r2['errors']);
        $this->assertSame(0, Recensement::withoutGlobalScopes()->count());
        $this->assertNothingWritten($sansCarre['uuid']);
        $this->assertNothingWritten($sansRien['uuid']);

        // Même règle pour un administrateur (règle de donnée, pas de périmètre).
        $admin = $this->makeUser('ROLE_ADMIN');
        $adm = $this->menage(null, null);
        $res = $this->push($admin, ['menages' => [$adm]])->assertOk();
        $this->assertDenied($res, $adm['uuid'], 'rejected', 'validation', 'quartier est obligatoire');
        $this->assertSame(0, Recensement::withoutGlobalScopes()->count());
        $this->assertNothingWritten($adm['uuid']);
    }

    public function test_carre_hors_du_quartier_indique_refuse(): void
    {
        $m = $this->menage($this->q2, $this->c1); // C1 appartient à Q1

        $res = $this->push($this->userA, ['menages' => [$m]])->assertOk();
        $r = $this->assertDenied($res, $m['uuid'], 'rejected', 'validation', "n'appartient pas au quartier");
        $this->assertArrayHasKey('carre_id', $r['errors']);
        $this->assertNothingWritten($m['uuid']);
    }

    public function test_fiche_existante_d_une_autre_zone_non_ecrasee(): void
    {
        $m = $this->menage($this->q2, $this->c2, ['chefNom' => 'TEST_Original']);
        $this->push($this->userB, ['menages' => [$m]])->assertOk()->assertJsonPath('data.recensements.0', $m['uuid']);
        $before = $this->rawRow('recensements', $m['uuid']);
        $membresAvant = DB::table('membres_menage')->where('recensement_id', $m['uuid'])->orderBy('id')->get()->toArray();

        // A renvoie le même uuid en le « déplaçant » dans son carré : refus, fiche intacte.
        $hijack = array_merge($m, ['quartierId' => $this->q1->id, 'carreId' => $this->c1->id, 'chefNom' => 'TEST_Pirate']);
        $res = $this->push($this->userA, ['menages' => [$hijack]])->assertOk();
        $this->assertDenied($res, $m['uuid'], 'rejected', 'out_of_scope', 'hors de votre zone');

        $fresh = Recensement::withoutGlobalScopes()->find($m['uuid']);
        $this->assertSame('TEST_Original', $fresh->chef_nom);
        $this->assertSame($this->userB->agent->id, $fresh->enqueteur_id);
        $this->assertSame((string) $this->c2->id, (string) $fresh->carre_id);
        $this->assertEquals($before, $this->rawRow('recensements', $m['uuid']), 'aucune colonne modifiée');
        $this->assertEquals($membresAvant, DB::table('membres_menage')->where('recensement_id', $m['uuid'])->orderBy('id')->get()->toArray());
        $this->assertSame(0, DB::table('historique_recensements')->where('recensement_id', $m['uuid'])->where('action', 'resoumission_terrain')->count());
    }

    public function test_fiche_d_un_autre_enqueteur_de_la_meme_zone_non_reattribuee(): void
    {
        [$userA2] = $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $this->q1, 'carre' => $this->c1]]);
        $m = $this->menage($this->q1, $this->c1, ['chefNom' => 'TEST_Original']);
        $this->push($this->userA, ['menages' => [$m]])->assertOk()->assertJsonPath('data.recensements.0', $m['uuid']);
        $before = $this->rawRow('recensements', $m['uuid']);

        // Ancien : 207 + « autre enquêteur » dans errors[]. Nouveau (§3.6 règle 4) : conflict/owned_by_other_agent.
        $res = $this->push($userA2, ['menages' => [array_merge($m, ['chefNom' => 'TEST_Autre'])]])->assertOk();
        $this->assertDenied($res, $m['uuid'], 'conflict', 'owned_by_other_agent', 'autre enquêteur');
        $res->assertJsonPath('data.summary.conflict', 1);
        $fresh = Recensement::withoutGlobalScopes()->find($m['uuid']);
        $this->assertSame('TEST_Original', $fresh->chef_nom);
        $this->assertSame($this->userA->agent->id, $fresh->enqueteur_id);
        $this->assertEquals($before, $this->rawRow('recensements', $m['uuid']), 'fiche serveur non modifiée');

        // Le propriétaire peut renvoyer sa fiche (rejeu / correction).
        $res = $this->push($this->userA, ['menages' => [array_merge($m, ['chefNom' => 'TEST_Corrige'])]])->assertOk();
        $this->assertContains($this->resultFor($res, $m['uuid'])['status'], ['accepted', 'incomplete']);
        $this->assertSame('TEST_Corrige', Recensement::withoutGlobalScopes()->find($m['uuid'])->chef_nom);
        $this->assertSame($this->userA->agent->id, Recensement::withoutGlobalScopes()->find($m['uuid'])->enqueteur_id);
    }

    public function test_roles_lecture_seule_refuses(): void
    {
        foreach (['ROLE_CHEF_CARRE', 'ROLE_DELEGUE'] as $slug) {
            [$lecteur] = $this->fieldAgent($slug, [['quartier' => $this->q1, 'carre' => $this->c1]]);
            $m = $this->menage($this->q1, $this->c1);
            $h = ['uuid' => (string) Str::uuid(), 'numero_porte' => 'TEST_R', 'adresse' => 'TEST_Rue R', 'quartier_id' => $this->q1->id, 'carre_id' => $this->c1->id];
            $o = ['uuid' => (string) Str::uuid(), 'nomCommercial' => 'TEST_OpR '.$slug, 'quartierId' => $this->q1->id, 'carreId' => $this->c1->id];

            $res = $this->push($lecteur, ['menages' => [$m], 'habitats' => [$h], 'operateurs' => [$o]])->assertOk();
            foreach ([$m, $h, $o] as $fiche) {
                $this->assertDenied($res, $fiche['uuid'], 'rejected', 'forbidden_role', 'Votre rôle ne permet pas');
                $this->assertNothingWritten($fiche['uuid']);
            }
            $res->assertJsonPath('data.summary.rejected', 3);
        }
    }

    public function test_agent_sans_affectation_active_refuse(): void
    {
        [$sansAff] = $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $this->q1, 'carre' => $this->c1, 'date_fin' => now()->subDay()]]);
        $m = $this->menage($this->q1, $this->c1);

        $res = $this->push($sansAff, ['menages' => [$m]])->assertOk();
        $this->assertDenied($res, $m['uuid'], 'rejected', 'out_of_scope', "n'est pas dans votre zone");
        $this->assertNothingWritten($m['uuid']);

        // Agent sans aucune affectation (jamais affecté) : même refus.
        [$jamais] = $this->fieldAgent('ROLE_ENQUETEUR', []);
        $m2 = $this->menage($this->q1, $this->c1);
        $res = $this->push($jamais, ['menages' => [$m2]])->assertOk();
        $this->assertDenied($res, $m2['uuid'], 'rejected', 'out_of_scope', "n'est pas dans votre zone");
        $this->assertNothingWritten($m2['uuid']);
    }

    public function test_administrateur_ecrit_partout_avec_localisation_valide(): void
    {
        $admin = $this->makeUser('ROLE_ADMIN');
        $m = $this->menage($this->q2, $this->c2);

        $this->push($admin, ['menages' => [$m]])->assertOk();
        $this->assertNotNull(Recensement::withoutGlobalScopes()->find($m['uuid']));
    }

    public function test_habitat_et_operateur_soumis_aux_memes_regles(): void
    {
        $habitatOk = ['uuid' => (string) Str::uuid(), 'numero_porte' => 'TEST_1', 'adresse' => 'TEST_Rue H', 'quartier_id' => $this->q1->id, 'carre_id' => $this->c1->id];
        $habitatKo = ['uuid' => (string) Str::uuid(), 'numero_porte' => 'TEST_2', 'adresse' => 'TEST_Rue H', 'quartier_id' => $this->q2->id, 'carre_id' => $this->c2->id];
        $habitatSansCarre = ['uuid' => (string) Str::uuid(), 'numero_porte' => 'TEST_3', 'adresse' => 'TEST_Rue H', 'quartier_id' => $this->q1->id];
        $opOk = ['uuid' => (string) Str::uuid(), 'nomCommercial' => 'TEST_OpOk', 'raisonSociale' => '', 'quartierId' => $this->q1->id, 'carreId' => $this->c1->id];
        $opKo = ['uuid' => (string) Str::uuid(), 'nomCommercial' => 'TEST_OpKo', 'raisonSociale' => '', 'quartierId' => $this->q1->id, 'carreId' => $this->c1bis->id];
        $opHorsQuartier = ['uuid' => (string) Str::uuid(), 'nomCommercial' => 'TEST_OpHQ', 'quartierId' => $this->q2->id, 'carreId' => $this->c1->id];

        // Ancien : 207. Nouveau (§3.6) : 200, résultats par fiche.
        $res = $this->push($this->userA, [
            'habitats' => [$habitatOk, $habitatKo, $habitatSansCarre],
            'operateurs' => [$opOk, $opKo, $opHorsQuartier],
        ])->assertOk();
        $res->assertJsonPath('data.maisons', [$habitatOk['uuid']])->assertJsonPath('data.operateurs', [$opOk['uuid']]);
        $res->assertJsonPath('data.summary.rejected', 4);

        $this->assertContains($this->resultFor($res, $habitatOk['uuid'])['status'], ['accepted', 'incomplete']);
        $this->assertContains($this->resultFor($res, $opOk['uuid'])['status'], ['accepted', 'incomplete']);
        $this->assertSame('habitat', $this->assertDenied($res, $habitatKo['uuid'], 'rejected', 'out_of_scope', "n'est pas dans votre zone")['type']);
        $this->assertDenied($res, $habitatSansCarre['uuid'], 'rejected', 'validation', 'indiquez le carré');
        $this->assertSame('operateur', $this->assertDenied($res, $opKo['uuid'], 'rejected', 'out_of_scope', "n'est pas dans votre zone")['type']);
        $this->assertDenied($res, $opHorsQuartier['uuid'], 'rejected', 'validation', "n'appartient pas au quartier");

        foreach ([$habitatKo, $habitatSansCarre, $opKo, $opHorsQuartier] as $ko) {
            $this->assertNothingWritten($ko['uuid']);
        }
        $this->assertNull(Maison::withoutGlobalScopes()->find($habitatKo['uuid']));
        $this->assertNull(Operateur::withoutGlobalScopes()->find($opKo['uuid']));

        // Opérateur existant d'un autre enquêteur de la même zone : conflict, aucune créance supplémentaire.
        [$userA2] = $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $this->q1, 'carre' => $this->c1]]);
        $creances = DB::table('taxe_operateurs')->where('operateur_id', $opOk['uuid'])->count();
        $before = $this->rawRow('operateurs', $opOk['uuid']);
        $res = $this->push($userA2, ['operateurs' => [array_merge($opOk, ['nomCommercial' => 'TEST_OpVole'])]])->assertOk();
        $this->assertDenied($res, $opOk['uuid'], 'conflict', 'owned_by_other_agent', 'autre enquêteur');
        $this->assertEquals($before, $this->rawRow('operateurs', $opOk['uuid']));
        $this->assertSame($creances, DB::table('taxe_operateurs')->where('operateur_id', $opOk['uuid'])->count());

        // Habitat existant d'une autre zone repris par A : out_of_scope, fiche intacte.
        $hB = ['uuid' => (string) Str::uuid(), 'numero_porte' => 'TEST_B', 'adresse' => 'TEST_Rue B', 'quartier_id' => $this->q2->id, 'carre_id' => $this->c2->id];
        $this->push($this->userB, ['habitats' => [$hB]])->assertOk()->assertJsonPath('data.maisons.0', $hB['uuid']);
        $before = $this->rawRow('maisons', $hB['uuid']);
        $res = $this->push($this->userA, ['habitats' => [array_merge($hB, ['quartier_id' => $this->q1->id, 'carre_id' => $this->c1->id, 'adresse' => 'TEST_Pirate'])]])->assertOk();
        $this->assertDenied($res, $hB['uuid'], 'rejected', 'out_of_scope', 'hors de votre zone');
        $this->assertEquals($before, $this->rawRow('maisons', $hB['uuid']));
    }

    public function test_decisions_et_codes_de_la_brique(): void
    {
        $auth = app(RecordWriteAuthorization::class);
        [$chef] = $this->fieldAgent('ROLE_CHEF_CARRE', [['quartier' => $this->q1, 'carre' => $this->c1]]);

        $cases = [
            [$auth->canWriteRecord($this->userA, $this->q1->id, $this->c1->id), null, null, null],
            [$auth->canWriteRecord($this->userA, $this->q1->id, null), WriteDecision::LOCATION_REQUIRED, 'validation', 'rejected'],
            [$auth->canWriteRecord($this->userA, $this->q1->id, (string) Str::uuid()), WriteDecision::UNKNOWN_LOCATION, 'validation', 'rejected'],
            [$auth->canWriteRecord($this->userA, $this->q2->id, $this->c1->id), WriteDecision::CARRE_NOT_IN_QUARTIER, 'validation', 'rejected'],
            [$auth->canWriteRecord($this->userA, $this->q1->id, $this->c1bis->id), WriteDecision::OUT_OF_SCOPE, 'out_of_scope', 'rejected'],
            [$auth->canWriteRecord($chef, $this->q1->id, $this->c1->id), WriteDecision::FORBIDDEN_ROLE, 'forbidden_role', 'rejected'],
            [$auth->canWriteRecord(null, $this->q1->id, $this->c1->id), WriteDecision::UNAUTHENTICATED, 'forbidden_role', 'rejected'],
        ];
        foreach ($cases as $i => [$d, $code, $reason, $status]) {
            $this->assertSame($code, $d->code, "cas $i");
            $this->assertSame($reason, $d->reason(), "cas $i");
            $this->assertSame($status, $d->syncStatus(), "cas $i");
        }

        $other = new Recensement(['quartier_id' => $this->q1->id, 'carre_id' => $this->c1->id]);
        $other->enqueteur_id = (string) Str::uuid();
        $d = $auth->canWriteRecord($this->userA, $this->q1->id, $this->c1->id, $other);
        $this->assertSame(WriteDecision::OWNED_BY_OTHER_AGENT, $d->code);
        $this->assertSame('conflict', $d->syncStatus());
        $this->assertSame(409, $d->httpStatus());

        $this->assertSame(422, $auth->canWriteRecord($this->userA, null, null)->httpStatus());
        $this->assertSame(403, $auth->canWriteRecord($this->userA, $this->q2->id, $this->c2->id)->httpStatus());
    }
}
