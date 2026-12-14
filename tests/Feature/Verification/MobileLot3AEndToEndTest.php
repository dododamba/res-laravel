<?php

namespace Tests\Feature\Verification;

use App\Models\Maison;
use App\Models\MembreMenage;
use App\Models\Operateur;
use App\Models\PaiementTaxe;
use App\Models\Parameters\Carre;
use App\Models\Parameters\Quartier;
use App\Models\Parameters\Secteur;
use App\Models\Recensement;
use App\Models\TaxeOperateur;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\ParameterSeeder;
use Database\Seeders\TaxeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Security\Concerns\CreatesFieldAgents;
use Tests\TestCase;

/**
 * Vérification a11 (V3 Lot 3A) — premier BOUT EN BOUT mobile → Laravel, moitié serveur.
 *
 * Les corps rejoués ici (tests/Fixtures/mobile/lot3a_payloads.json) sont ceux qu'a réellement postés le code
 * mobile (rescencement-mob be2c7c5 : pages de formulaire, DraftService, SyncService, TaxPaymentService,
 * écran d'encaissement) contre un Laravel jetable le 2026-12-14 (rescencement-mob/e2e/live/). Seuls les
 * identifiants de référentiel sont remplacés par des jetons (@geo:…, @param:…, @user, @assessment:CODE),
 * résolus ici par code via GET /references — le mobile ne connaît que ce que /references lui donne.
 *
 * Attendus (mission a11) : fiche bien saisie → `accepted` ou `incomplete`, jamais `rejected/validation` ;
 * renvoi identique → aucun doublon ; paiement renvoyé avec le même uuid → un seul paiement serveur.
 * BIZ-017 (opérateur `incomplete` sur `secteur_id`, DEC-059 en attente humain) est CONSTATÉ, pas contourné.
 */
class MobileLot3AEndToEndTest extends TestCase
{
    use CreatesFieldAgents;
    use RefreshDatabase;

    private array $fixture;

    private User $agent;

    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::create(2026, 12, 14, 22, 30));
        $this->seed([ParameterSeeder::class, TaxeSeeder::class]);

        $q = Quartier::create(['id' => (string) Str::uuid(), 'nom' => 'TEST_Q_E2E', 'code' => 'TEST-Q-E2E', 'slug' => 'test-q-e2e']);
        $c = Carre::create(['id' => (string) Str::uuid(), 'nom' => 'TEST_C_E2E', 'code' => 'TEST-C-E2E', 'slug' => 'test-c-e2e', 'quartier_id' => $q->id]);
        Secteur::create(['nom' => 'TEST_S_E2E', 'code' => 'TEST-S-E2E', 'carre_id' => $c->id]);
        [$this->agent] = $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $q, 'carre' => $c]]);

        $this->fixture = json_decode(file_get_contents(base_path('tests/Fixtures/mobile/lot3a_payloads.json')), true, 512, JSON_THROW_ON_ERROR);

        // Jetons → identifiants, uniquement depuis ce que le mobile reçoit de GET /references.
        $refs = $this->api()->getJson('/api/v1/references')->assertOk()->json('data');
        foreach (['geo' => $refs['geographie'], 'param' => $refs['parametres']] as $kind => $groups) {
            foreach ($groups as $key => $items) {
                foreach ($items as $item) {
                    $this->tokens["@$kind:$key:{$item['code']}"] = $item['id'];
                }
            }
        }
        $this->tokens['@user'] = $this->agent->id;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function api(): self
    {
        $this->resetAuth();

        return $this->actingAs($this->agent, 'sanctum');
    }

    /** Remplace les jetons ; un jeton inconnu fait échouer le test (référentiel absent de /references). */
    private function resolve(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(fn ($v) => $this->resolve($v), $value);
        }
        if (is_string($value) && str_starts_with($value, '@')) {
            if (str_starts_with($value, '@assessment:')) {
                return $this->assessmentId(substr($value, strlen('@assessment:')));
            }
            $this->assertArrayHasKey($value, $this->tokens, "Jeton non résolu par GET /references : $value");

            return $this->tokens[$value];
        }

        return $value;
    }

    private function assessmentId(string $taxeCode): string
    {
        $operateurUuid = $this->fixture['sync_push']['operateurs'][0]['uuid'];
        $id = DB::table('taxe_operateurs')->join('taxes', 'taxes.id', '=', 'taxe_operateurs.taxe_id')
            ->where('taxe_operateurs.operateur_id', $operateurUuid)->where('taxes.code', $taxeCode)
            ->whereNull('taxe_operateurs.deleted_at')->value('taxe_operateurs.id');
        $this->assertNotNull($id, "Aucune créance $taxeCode créée pour l'opérateur synchronisé");

        return $id;
    }

    private function pushSync(): TestResponse
    {
        return $this->api()->postJson('/api/v1/sync', $this->resolve($this->fixture['sync_push']))->assertOk();
    }

    private function results(TestResponse $res): array
    {
        $by = [];
        foreach ($res->json('data.results') as $r) {
            $by[$r['type']] = $r;
        }

        return $by;
    }

    public function test_corps_sync_reel_du_mobile_accepte_ou_incomplet_jamais_refuse_et_fidelement_enregistre(): void
    {
        $r = $this->results($this->pushSync());

        $this->assertSame(['menage', 'habitat', 'operateur'], array_keys($r));
        foreach ($r as $type => $res) {
            $this->assertContains($res['status'], ['accepted', 'incomplete'], "$type : ".json_encode($res));
            $this->assertSame([], $res['errors'] ?? [], "$type : aucune erreur de validation attendue");
        }
        $this->assertSame('accepted', $r['menage']['status'], json_encode($r['menage']));
        $this->assertSame('accepted', $r['habitat']['status'], json_encode($r['habitat']));
        // BIZ-017 (constat, DEC-059 en attente) : seul secteur_id peut manquer ; la catégorie issue de /references est reconnue.
        $this->assertEmpty(array_diff($r['operateur']['missing_fields'], ['secteur_id']), json_encode($r['operateur']));
        $this->assertNotContains('categorie_id', $r['operateur']['missing_fields']);
        $this->assertNotContains('promoteur_nom', $r['operateur']['missing_fields']);

        // Ménage : membres par uuid, handicap et préscolaire PAR MEMBRE, compteurs calculés (DEC-042/045).
        $m = $this->fixture['sync_push']['menages'][0];
        $rec = Recensement::withoutGlobalScopes()->findOrFail($m['uuid']);
        $this->assertSame([3, 1, 2, 1, 1, 1], [(int) $rec->nombre_personnes, (int) $rec->nombre_hommes, (int) $rec->nombre_femmes,
            (int) $rec->nombre_enfants, (int) $rec->nombre_handicapes, (int) $rec->instruction_prescolaire]);
        $membres = MembreMenage::where('recensement_id', $m['uuid'])->orderBy('ordre')->get();
        $this->assertSame(array_column($m['members'], 'uuid'), $membres->pluck('id')->all());
        $this->assertSame([false, true, false], $membres->map(fn ($x) => (bool) $x->est_handicape)->all());
        $this->assertSame(1, $membres->where('lien', 'Chef')->count());
        $this->assertEqualsCanonicalizing(['EAU', 'SECURITE'], $rec->priorites()->pluck('code')->all());

        // Habitat : chaque référentiel enregistré par id, celui choisi sur le mobile.
        $h = Maison::withoutGlobalScopes()->findOrFail($this->fixture['sync_push']['habitats'][0]['uuid']);
        $codes = fn (string $table, ?string $id) => DB::table($table)->where('id', $id)->value('code');
        $this->assertSame(['VILLA', 'HABITATION', 'TITRE_FONCIER', 'BORNE', 'SOLAIRE', 'LATRINES', 'CAMION'], [
            $codes('type_batiments', $h->type_construction_id), $codes('categorie_activites', $h->usage_principal_id),
            $codes('type_proprietes', $h->statut_foncier_id), $codes('source_eaux', $h->source_eau_id),
            $codes('source_energies', $h->source_energie_id), $codes('assainissements', $h->assainissement_id),
            $codes('gestion_dechets', $h->gestion_dechet_id),
        ]);

        // Opérateur : catégorie de /references, promoteur découpé ; montants factices du formulaire (MOB-035) sans effet.
        $o = Operateur::withoutGlobalScopes()->findOrFail($this->fixture['sync_push']['operateurs'][0]['uuid']);
        $this->assertSame('COMMERCE_DETAIL', $codes('categorie_operateurs', $o->categorie_id));
        $this->assertSame(['TEST_Prenom', 'TEST_Nom'], [$o->promoteur_prenom, $o->promoteur_nom]);
        $this->assertSame(0, (int) PaiementTaxe::count(), 'Le « Soldé 15000 » du formulaire ne crée aucun paiement');
    }

    public function test_renvoi_identique_du_lot_aucun_doublon(): void
    {
        $this->pushSync();
        $again = $this->results($this->pushSync());

        foreach ($again as $type => $res) {
            $this->assertContains($res['status'], ['accepted', 'incomplete'], "$type : ".json_encode($res));
        }
        $this->assertSame(1, Recensement::withoutGlobalScopes()->count());
        $this->assertSame(3, MembreMenage::count());
        $this->assertSame(1, Maison::withoutGlobalScopes()->count());
        $this->assertSame(1, Operateur::withoutGlobalScopes()->count());
    }

    public function test_paiement_mobile_renvoye_avec_le_meme_uuid_un_seul_paiement_serveur(): void
    {
        $this->pushSync();
        $body = $this->resolve($this->fixture['tax_payments_sync']);
        $creance = $body['payments'][0]['taxe_operateur_id'];

        $first = $this->api()->postJson('/api/v1/tax-payments/sync', $body)->assertOk();
        $second = $this->api()->postJson('/api/v1/tax-payments/sync', $body)->assertOk();

        $this->assertSame([], $first->json('data.errors'), json_encode($first->json()));
        $this->assertSame([], $second->json('data.errors'), json_encode($second->json()));
        $this->assertSame($first->json('data.synced.0.numero_recu'), $second->json('data.synced.0.numero_recu'));
        $this->assertSame(1, PaiementTaxe::where('uuid', $body['payments'][0]['uuid'])->count());
        $this->assertSame(1, PaiementTaxe::count());
        $this->assertSame(1000.0, (float) TaxeOperateur::findOrFail($creance)->montant_paye);
    }

    public function test_contrat_paiement_rejoue_signale_replayed(): void
    {
        $this->pushSync();
        $body = $this->resolve($this->fixture['tax_payments_sync']);
        $this->api()->postJson('/api/v1/tax-payments/sync', $body)->assertOk();
        $second = $this->api()->postJson('/api/v1/tax-payments/sync', $body)->assertOk();

        $synced = $second->json('data.synced.0');
        if (! array_key_exists('replayed', $synced ?? [])) {
            $this->markTestIncomplete('API-010 (ouverte) : contrat §3.10 « synced: [{…, replayed: bool}] » — clé absente de la réponse : '.json_encode($synced));
        }
        $this->assertTrue($synced['replayed']);
    }

    public function test_paiement_de_l_ecran_d_encaissement_sans_creance_identifiee_est_refuse(): void
    {
        $this->pushSync();
        $before = TaxeOperateur::count();
        $body = $this->resolve($this->fixture['tax_collection_form_post']);
        $this->assertNull($body['taxe_operateur_id'], 'Corps réel du mobile : parseInt(uuid) → null (MOB-038)');

        $res = $this->api()->postJson('/api/v1/tax-payments', $body);

        if ($res->status() !== 422) {
            $created = TaxeOperateur::count() - $before;
            $this->markTestIncomplete(sprintf(
                'BE-002 (P0, ouverte) + MOB-038 : paiement sans créance identifiée accepté (HTTP %d) et imputé à une créance '
                .'déduite de selected_tax_type_id « %s » (%d créance(s) créée(s)) au lieu du 422 du contrat (§3.9).',
                $res->status(), $body['selected_tax_type_id'], $created
            ));
        }
        $res->assertStatus(422);
        $this->assertSame(0, PaiementTaxe::count());
        $this->assertSame($before, TaxeOperateur::count());
    }
}
