<?php

namespace Tests\Feature\Verification;

use App\Enums\TaxeStatut;
use App\Models\Affectation;
use App\Models\Agent;
use App\Models\Operateur;
use App\Models\PaiementTaxe;
use App\Models\Parameters\Fonction;
use App\Models\Parameters\Quartier;
use App\Models\Personne;
use App\Models\Recensement;
use App\Models\Taxe;
use App\Models\TaxeOperateur;
use App\Models\User;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Security\Concerns\CreatesFieldAgents;
use Tests\TestCase;

/**
 * V3 — Lot 0 : cas limites NON couverts par les tests des auteurs (vérification indépendante a11).
 * Une méthode = une anomalie corrigée (identifiant en tête du nom). Données préfixées TEST_.
 */
class LotZeroEdgeCasesTest extends TestCase
{
    use CreatesFieldAgents; // inclut CreatesSecurityActors
    use RefreshDatabase;

    /** @return array{0: Agent, 1: User, 2: Fonction} */
    private function agentWithUser(string $statut = 'actif'): array
    {
        $user = $this->makeUser('ROLE_ENQUETEUR');
        $fonction = Fonction::create(['id' => (string) Str::uuid(), 'nom' => 'TEST_Enq', 'code' => 'TEST-E'.Str::random(4), 'slug' => 'test-enq-'.Str::random(6)]);
        $personne = Personne::create(['id' => (string) Str::uuid(), 'nom' => 'TEST_P', 'prenom' => 'TEST', 'genre' => 'M', 'email' => 'test_'.Str::random(8).'@test.local']);
        $agent = Agent::create([
            'id' => (string) Str::uuid(), 'personne_id' => $personne->id, 'fonction_id' => $fonction->id,
            'matricule' => 'TEST-'.Str::random(6), 'statut' => $statut, 'user_id' => $user->id,
        ]);

        return [$agent, $user, $fonction];
    }

    /** @return array{0: Operateur, 1: TaxeOperateur} */
    private function operateurAvecTaxe(?int $quartierId = null): array
    {
        $op = Operateur::create(['id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'nom_commercial' => 'TEST_Op_'.Str::random(4), 'quartier_id' => $quartierId]);
        $taxe = Taxe::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'code' => 'TEST-T'.Str::random(3), 'nom' => 'TEST_Taxe',
            'montant' => 1000, 'mode_calcul' => 'fixe', 'periodicite' => 'annuelle', 'actif' => true,
        ]);
        $taxeOp = TaxeOperateur::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'operateur_id' => $op->id, 'taxe_id' => $taxe->id,
            'annee_fiscale' => 2026, 'montant_attendu' => 1000, 'montant_paye' => 0, 'reste_a_payer' => 1000,
            'date_limite' => now()->addDays(30), 'statut' => TaxeStatut::A_PAYER,
        ]);

        return [$op, $taxeOp];
    }

    /** DB-002 : RESTRICT ne doit pas casser l'archivage applicatif (suppression logique) d'un opérateur ou d'une taxe. */
    public function test_db002_suppression_logique_operateur_et_taxe_toujours_possible(): void
    {
        [$op, $taxeOp] = $this->operateurAvecTaxe();
        PaiementTaxe::create(['taxe_operateur_id' => $taxeOp->id, 'date_paiement' => now(), 'montant' => 10, 'mode_paiement' => 'Espèces']);

        $op->delete();
        $taxeOp->taxe->delete();

        $this->assertSoftDeleted('operateurs', ['id' => $op->id]);
        $this->assertSame(1, DB::table('paiement_taxes')->where('taxe_operateur_id', $taxeOp->id)->count());
        $this->assertSame(1, DB::table('taxe_operateurs')->where('id', $taxeOp->id)->count());
    }

    /** DB-003 : l'archivage d'un agent par l'API d'administration (suppression logique) reste possible malgré RESTRICT. */
    public function test_db003_archivage_agent_avec_affectation_par_api_admin(): void
    {
        [$agent, , $fonction] = $this->agentWithUser();
        $q = Quartier::create(['id' => (string) Str::uuid(), 'nom' => 'TEST_Q', 'code' => 'TEST-Q'.Str::random(3)]);
        Affectation::create(['agent_id' => $agent->id, 'fonction_id' => $fonction->id, 'quartier_id' => $q->id, 'date_debut' => now()->subDay()]);
        $admin = $this->makeUser('ROLE_SUPER_ADMIN');

        $this->actingAs($admin, 'sanctum')->deleteJson('/api/v1/admin/agents/'.$agent->id)->assertOk();

        $this->assertSoftDeleted('agents', ['id' => $agent->id]);
        $this->assertSame(1, DB::table('affectations')->where('agent_id', $agent->id)->count());
    }

    /** OPS-009 : UserSeeder appelé directement (db:seed --class=UserSeeder) en production ne crée aucun compte de démonstration. */
    public function test_ops009_user_seeder_appele_directement_en_production(): void
    {
        $original = $this->app['env'];
        $this->app['env'] = 'production';
        try {
            $before = DB::table('users')->count();
            $this->app->make(UserSeeder::class)->setContainer($this->app)->run();
            $this->assertSame($before, DB::table('users')->count());
        } finally {
            $this->app['env'] = $original;
        }
    }

    /** SEC-003 : un compte authentifié SANS aucun rôle est refusé ; un administrateur atteint toujours une route legacy. */
    public function test_sec003_compte_sans_role_refuse_et_admin_accepte(): void
    {
        $sansRole = User::create([
            'id' => (string) Str::uuid(), 'email' => 'test_sansrole@test.local', 'password' => bcrypt('TEST_pwd'),
            'firstname' => 'TEST', 'lastname' => 'TEST', 'is_active' => true, 'status' => 'active',
        ]);
        $this->actingAs($sansRole, 'sanctum')->getJson('/api/v1/taxes')->assertStatus(403)->assertJsonPath('code', 'forbidden');

        $this->resetAuth();
        $admin = $this->makeUser('ROLE_ADMIN');
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/taxes')->assertOk();
    }

    /** API-007 : 405 (méthode non permise) suit l'enveloppe d'erreur unique. */
    public function test_api007_methode_non_permise_dans_l_enveloppe(): void
    {
        $user = $this->makeUser('ROLE_ENQUETEUR');
        $this->actingAs($user, 'sanctum')->putJson('/api/v1/sync', [])
            ->assertStatus(405)
            ->assertJsonPath('success', false)
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('code', 'method_not_allowed')
            ->assertJsonStructure(['success', 'status', 'message', 'errors', 'code']);
    }

    /** BE-007 / API-007 : ressource introuvable (firstOrFail) sans nom de classe interne dans la réponse. */
    public function test_be007_operateur_introuvable_sans_fuite_de_classe(): void
    {
        config(['app.debug' => false]); // comportement de production (le détail n'est ajouté qu'en debug, API-007)
        $user = $this->makeUser('ROLE_ENQUETEUR');
        $response = $this->actingAs($user, 'sanctum')->getJson('/api/v1/operators/'.Str::uuid().'/taxes');

        $response->assertStatus(404)->assertJsonPath('code', 'not_found');
        $this->assertStringNotContainsString('App\\\\Models', $response->getContent());
        $this->assertStringNotContainsString('No query results', $response->getContent());
    }

    /**
     * BE-024 : un rejeu du MÊME lot hors ligne (même uuid) via /sync reste accepté (idempotent), sans doublon ni 409.
     *
     * QA-005 (a11, V3 Lot 1-2) : l'enquêteur reçoit une affectation et la fiche porte quartier + carré
     * (DEC-041 / SEC-004 : sans eux, rejected). Contrat §3.6 règle 6 : même uuid + même contenu → même
     * résultat, aucune écriture (version, updated_at inchangés), aucune créance supplémentaire (BE-034).
     * `raisonSociale` n'est plus nécessaire (SYNC-013 : plus d'« Undefined array key »).
     */
    public function test_be024_rejeu_sync_meme_uuid_operateur_idempotent(): void
    {
        $q = $this->quartier('RJ');
        $c = $this->carre($q, 'RJ');
        [$user] = $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $q, 'carre' => $c]]);
        $id = (string) Str::uuid();
        $lot = ['operateurs' => [['uuid' => $id, 'nomCommercial' => 'TEST_Rejeu', 'rccm' => 'TEST-RCCM-RJ', 'adresse' => 'TEST_Rue', 'quartierId' => $q->id, 'carreId' => $c->id]]];

        $first = $this->actingAs($user, 'sanctum')->postJson('/api/v1/sync', $lot)->assertOk()->assertJsonPath('data.operateurs.0', $id);
        $this->assertContains($first->json('data.results.0.status'), ['accepted', 'incomplete']);
        $row = (array) DB::table('operateurs')->where('id', $id)->first();
        $creances = DB::table('taxe_operateurs')->where('operateur_id', $id)->count();

        $this->travel(5)->minutes();
        $second = $this->actingAs($user, 'sanctum')->postJson('/api/v1/sync', $lot)->assertOk()->assertJsonPath('data.operateurs.0', $id);
        $this->assertSame($first->json('data.results.0.status'), $second->json('data.results.0.status'));
        $this->assertSame($first->json('data.results.0.missing_fields'), $second->json('data.results.0.missing_fields'));
        $this->assertSame(1, Operateur::withoutGlobalScopes()->where('rccm', 'TEST-RCCM-RJ')->count());
        $this->assertEquals($row, (array) DB::table('operateurs')->where('id', $id)->first(), 'rejeu : aucune écriture');
        $this->assertSame($creances, DB::table('taxe_operateurs')->where('operateur_id', $id)->count());
    }

    /** SEC-010 : la casse de l'email ne permet pas de contourner la limite d'échecs par compte. */
    public function test_sec010_variation_de_casse_ne_contourne_pas_la_limite(): void
    {
        $user = $this->makeUser('ROLE_ENQUETEUR', ['email' => 'test_casse@test.local']);
        foreach (['TEST_CASSE@test.local', 'Test_Casse@test.local', 'test_casse@TEST.local', 'TEST_casse@test.local', 'test_CASSE@test.local'] as $variante) {
            $this->postJson('/api/v1/auth/login', ['email' => $variante, 'password' => 'mauvais']);
        }

        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'TEST_password123'])->assertStatus(429);
    }

    /** SEC-009 : un jeton révoqué par logout n'ouvre plus aucune route authentifiée. */
    public function test_sec009_jeton_apres_logout_refuse(): void
    {
        $user = $this->makeUser('ROLE_ENQUETEUR');
        $token = $this->tokenFor($user);

        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertOk();
        $this->resetAuth();
        $this->withToken($token)->getJson('/api/v1/auth/profile')->assertStatus(401);
        $this->assertNotNull(config('sanctum.expiration'), 'Une expiration par défaut doit exister.');
    }

    /** SEC-015 : préflight d'une origine autorisée sans en-tête Allow-Credentials ; origine « null » refusée. */
    public function test_sec015_origine_null_refusee(): void
    {
        // Liste par défaut du fichier (indépendante d'un éventuel CORS_ALLOWED_ORIGINS local).
        config(['cors.allowed_origins' => ['https://localhost', 'http://localhost', 'capacitor://localhost', 'ionic://localhost', 'http://localhost:8100']]);
        $response = $this->call('OPTIONS', '/api/v1/sync', [], [], [], [
            'HTTP_ORIGIN' => 'null',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        ]);
        $this->assertNotSame('null', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertNotSame('*', $response->headers->get('Access-Control-Allow-Origin'));
    }

    /** BE-010 : un agent sans affectation ne reçoit pas les statistiques globales mises en cache par un administrateur. */
    public function test_be010_agent_sans_affectation_apres_visite_admin(): void
    {
        (new \ReflectionProperty($this->app, 'isRunningInConsole'))->setValue($this->app, false);
        $q = Quartier::create(['id' => (string) Str::uuid(), 'nom' => 'TEST_Q', 'code' => 'TEST-QZ']);
        Recensement::create(['id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'quartier_id' => $q->id, 'chef_nom' => 'TEST_Chef']);
        [, $agentUser] = $this->agentWithUser();
        $admin = $this->makeUser('ROLE_ADMIN');

        $this->actingAs($admin)->get('/')->assertOk()->assertViewHas('stats', fn ($s) => (int) $s['total_menages'] === 1);
        $this->resetAuth();
        $this->actingAs($agentUser)->get('/')->assertOk()->assertViewHas('stats', fn ($s) => (int) $s['total_menages'] === 0);
    }

    /** BE-028 : une année invalide ne provoque ni erreur 500 ni fuite de toutes les années. */
    public function test_be028_annee_invalide(): void
    {
        [, $taxeOp] = $this->operateurAvecTaxe();
        PaiementTaxe::create(['taxe_operateur_id' => $taxeOp->id, 'date_paiement' => '2026-05-05 10:00:00', 'montant' => 10, 'mode_paiement' => 'Espèces']);

        $this->assertSame(0, PaiementTaxe::payesEnAnnee('abc')->count());
        $this->assertSame(0, PaiementTaxe::payesEnAnnee('2026 OR 1=1')->count());
        $this->assertSame(1, PaiementTaxe::payesEnAnnee('2026')->count());
        $admin = $this->makeUser('ROLE_ADMIN');
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/paiements?annee=abc')->assertOk();
    }

    /** OPS-014 : un email invalide est refusé et rien n'est créé. */
    public function test_ops014_email_invalide_refuse(): void
    {
        $before = User::count();
        $this->artisan('app:create-admin', ['email' => 'pas-un-email', '--password' => 'TEST_Tr3s-Solide-Pwd!', '--firstname' => 'TEST', '--lastname' => 'TEST'])
            ->assertFailed();
        $this->assertSame($before, User::count());
    }

    /** SEC-023 : un compte archivé (suppression logique) ne peut pas se connecter au back-office. */
    public function test_sec023_compte_archive_refuse_en_web(): void
    {
        $user = $this->makeUser('ROLE_ADMIN', ['email' => 'test_archive@test.local']);
        $user->delete();

        $this->from('/login')->post('/login', ['email' => 'test_archive@test.local', 'password' => 'TEST_password123'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }
}
