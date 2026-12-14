<?php

namespace Tests\Feature\Backend;

use App\Models\Parameters\BesoinPrioritaire;
use App\Models\Recensement;
use App\Services\Census\HouseholdCompositionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Sync\Concerns\SyncFixtures;
use Tests\TestCase;

/**
 * DB-005 / DEC-045 / DEC-047 étape 2 : compteurs du ménage.
 *   (a) chef compté parmi les jeunes s'il est dans la tranche, jamais parmi les enfants ;
 *   (b) instruction comptée sur tous les membres ;
 *   (c) « Préscolaire » → compteur dédié instruction_prescolaire ;
 *   (d) nombre_handicapes = somme des membres marqués handicapés.
 * Un compteur dont l'information manque vaut NULL (DEC-019). Le serveur écrase les compteurs envoyés.
 */
class HouseholdCountersDec045Test extends TestCase
{
    use RefreshDatabase, SyncFixtures;

    private HouseholdCompositionService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(HouseholdCompositionService::class);
    }

    private function membre(array $attributes): array
    {
        return array_merge(['id' => (string) Str::uuid(), 'nom' => 'TEST_Nom', 'prenom' => 'TEST_Prenom', 'sexe' => 'M'], $attributes);
    }

    public function test_la_configuration_livree_applique_dec_045(): void
    {
        $this->assertSame('tous', config('census.menage.instruction_portee'));
        $this->assertSame('instruction_prescolaire', config('census.menage.instruction_niveaux.Prescolaire'));
        $this->assertSame('instruction_prescolaire', config('census.menage.instruction_niveaux.Préscolaire'));
        $this->assertContains('instruction_prescolaire', HouseholdCompositionService::COUNTERS);
    }

    public function test_chef_jeune_compte_parmi_les_jeunes_jamais_parmi_les_enfants(): void
    {
        $chefJeune = $this->service->computeCounters([
            $this->membre(['lien' => 'Chef', 'age' => 20]),
            $this->membre(['lien' => 'Enfant', 'age' => 3]),
        ]);
        $this->assertSame(1, $chefJeune['nombre_jeunes'], 'chef de 20 ans : jeune');
        $this->assertSame(1, $chefJeune['nombre_enfants'], 'seul l\'enfant de 3 ans');

        // Chef mineur (12 ans) : jamais compté parmi les enfants, ni parmi les jeunes (< 15).
        $chefMineur = $this->service->computeCounters([
            $this->membre(['lien' => 'Chef', 'age' => 12]),
            $this->membre(['lien' => 'Frère/Sœur', 'age' => 9]),
        ]);
        $this->assertSame(1, $chefMineur['nombre_enfants']);
        $this->assertSame(0, $chefMineur['nombre_jeunes']);
    }

    public function test_age_du_chef_inconnu_enfants_calcules_jeunes_null(): void
    {
        $counters = $this->service->computeCounters([
            $this->membre(['lien' => 'Chef', 'age' => null]),
            $this->membre(['lien' => 'Enfant', 'age' => 6]),
        ]);

        $this->assertSame(1, $counters['nombre_enfants'], 'l\'âge du chef ne sert pas au compte des enfants');
        $this->assertNull($counters['nombre_jeunes'], 'le chef pourrait être jeune : inconnu');
    }

    public function test_instruction_de_tous_les_membres_et_prescolaire_dedie(): void
    {
        $counters = $this->service->computeCounters([
            $this->membre(['lien' => 'Chef', 'age' => 45, 'niveau_scolaire' => 'Supérieur']),
            $this->membre(['lien' => 'Conjoint(e)', 'age' => 40, 'niveau_scolaire' => 'Aucun']),
            $this->membre(['lien' => 'Enfant', 'age' => 16, 'niveau_scolaire' => 'Moyen']),
            $this->membre(['lien' => 'Enfant', 'age' => 9, 'niveau_scolaire' => 'Primaire']),
            $this->membre(['lien' => 'Enfant', 'age' => 4, 'niveau_scolaire' => 'Prescolaire']),
            $this->membre(['lien' => 'Enfant', 'age' => 3, 'niveau_scolaire' => 'Préscolaire']),
        ]);

        $this->assertSame([1, 2, 1, 1, 1], [
            $counters['instruction_aucun'], $counters['instruction_prescolaire'], $counters['instruction_primaire'],
            $counters['instruction_secondaire'], $counters['instruction_superieur'],
        ]);
    }

    public function test_instruction_null_si_le_niveau_d_un_membre_est_inconnu_ou_hors_liste(): void
    {
        foreach ([null, 'Doctorat'] as $niveau) {
            $counters = $this->service->computeCounters([
                $this->membre(['lien' => 'Chef', 'age' => 45, 'niveau_scolaire' => 'Supérieur']),
                $this->membre(['lien' => 'Enfant', 'age' => 1, 'niveau_scolaire' => $niveau]),
            ]);

            foreach (['instruction_aucun', 'instruction_prescolaire', 'instruction_primaire', 'instruction_secondaire', 'instruction_superieur'] as $column) {
                $this->assertNull($counters[$column], "$column doit être NULL (niveau ".var_export($niveau, true).')');
            }
        }
    }

    public function test_handicap_somme_des_membres_le_nombre_declare_est_ignore(): void
    {
        $counters = $this->service->computeCounters([
            $this->membre(['lien' => 'Chef', 'age' => 50, 'est_handicape' => true]),
            $this->membre(['lien' => 'Conjoint(e)', 'age' => 48, 'est_handicape' => false]),
            $this->membre(['lien' => 'Enfant', 'age' => 12, 'est_handicape' => '1']),
        ], 7);

        $this->assertSame(2, $counters['nombre_handicapes']);
    }

    public function test_handicap_null_si_l_information_manque_pour_un_membre(): void
    {
        $counters = $this->service->computeCounters([
            $this->membre(['lien' => 'Chef', 'age' => 50, 'est_handicape' => true]),
            $this->membre(['lien' => 'Enfant', 'age' => 12, 'est_handicape' => null]),
        ], 7);

        $this->assertNull($counters['nombre_handicapes'], 'information partielle : pas de somme, pas de repli');
    }

    public function test_handicap_repli_transitoire_sur_le_nombre_declare_desactivable(): void
    {
        $sansInfo = [$this->membre(['lien' => 'Chef', 'age' => 50]), $this->membre(['lien' => 'Enfant', 'age' => 5])];

        $this->assertTrue(config('census.menage.handicap_repli_declare'));
        $this->assertSame(1, $this->service->computeCounters($sansInfo, 1)['nombre_handicapes']);

        config(['census.menage.handicap_repli_declare' => false]);
        $this->assertNull($this->service->computeCounters($sansInfo, 1)['nombre_handicapes']);
    }

    public function test_sync_le_serveur_ecrase_les_compteurs_envoyes_par_le_client(): void
    {
        $this->setUpSyncFixtures();
        $besoin = BesoinPrioritaire::create(['nom' => 'TEST_Eau', 'code' => 'TEST-EAU']);

        $m = $this->menagePayload([
            'priorites' => [$besoin->id],
            'handicap' => 9, // ignoré : les membres portent l'information
            'instruction_prescolaire' => 9, 'instructionPrescolaire' => 9, 'nombre_enfants' => 9, 'nombre_jeunes' => 9,
            'members' => [
                ['uuid' => (string) Str::uuid(), 'nom' => 'TEST_Chef', 'prenom' => 'TEST_A', 'sexe' => 'M', 'age' => 30, 'lien' => 'Chef',
                    'profession' => 'TEST_Prof', 'niveauScolaire' => 'Primaire', 'estHandicape' => true],
                ['uuid' => (string) Str::uuid(), 'nom' => 'TEST_Enfant', 'prenom' => 'TEST_B', 'sexe' => 'F', 'age' => 4, 'lien' => 'Enfant',
                    'niveauScolaire' => 'Prescolaire', 'estHandicape' => false],
            ],
        ]);

        $r = $this->resultFor($this->syncPush($this->agentUser, ['menages' => [$m]])->assertOk(), $m['uuid']);
        $this->assertSame('accepted', $r['status'], json_encode($r));

        $rec = Recensement::withoutGlobalScopes()->findOrFail($m['uuid']);
        $this->assertSame(1, $rec->instruction_prescolaire);
        $this->assertSame(1, $rec->instruction_primaire);
        $this->assertSame(1, $rec->nombre_enfants, 'l\'enfant de 4 ans ; le chef jamais');
        $this->assertSame(1, $rec->nombre_jeunes, 'le chef de 30 ans');
        $this->assertSame(1, $rec->nombre_handicapes);
    }
}
