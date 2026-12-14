<?php

namespace Tests\Feature\Backend;

use App\Exceptions\DuplicateRecordException;
use App\Models\MembreMenage;
use App\Models\Recensement;
use App\Services\Census\HouseholdCompositionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * DB-005 / DEC-042 : compteurs du ménage calculés par le serveur à partir des membres (chef compris),
 * seuils d'âge centralisés dans config/census.php (DEC-015), règles DEC-045 (instruction de tous les membres,
 * chef jamais compté parmi les enfants, préscolaire dédié, handicap par membre). Cas DEC-045 détaillés :
 * HouseholdCountersDec045Test.
 */
class HouseholdCountersFromMembersTest extends TestCase
{
    use RefreshDatabase;

    private HouseholdCompositionService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(HouseholdCompositionService::class);
    }

    private function membre(array $attributes): array
    {
        return array_merge(['id' => (string) Str::uuid(), 'nom' => 'TEST_Nom', 'prenom' => 'TEST_Prenom'], $attributes);
    }

    private function menage(): Recensement
    {
        $id = (string) Str::uuid();
        $recensement = new Recensement(['adresse' => 'TEST_Adresse']);
        $recensement->id = $id;
        $recensement->uuid = $id;
        $recensement->save();

        return $recensement;
    }

    public function test_compteurs_calcules_depuis_les_membres_avec_seuils_dec_015(): void
    {
        $counters = $this->service->computeCounters([
            $this->membre(['lien' => 'Chef', 'sexe' => 'M', 'age' => 40, 'niveau_scolaire' => 'Moyen']),
            $this->membre(['lien' => 'Conjoint', 'sexe' => 'F', 'age' => 35, 'niveau_scolaire' => 'Primaire']),
            $this->membre(['lien' => 'Enfant', 'sexe' => 'F', 'age' => 15, 'niveau_scolaire' => 'Moyen']),
            $this->membre(['lien' => 'Enfant', 'sexe' => 'M', 'age' => 14, 'niveau_scolaire' => 'Primaire']),
            $this->membre(['lien' => 'Enfant', 'sexe' => 'M', 'age' => 2, 'niveau_scolaire' => 'Prescolaire']),
        ], 1);

        $this->assertSame([
            'nombre_personnes' => 5,
            'nombre_hommes' => 3,
            'nombre_femmes' => 2,
            'nombre_enfants' => 2,   // 14 et 2 ans (< 15)
            'nombre_jeunes' => 2,    // 15 et 35 ans (bornes incluses)
            'nombre_handicapes' => 1, // repli transitoire : aucun membre ne porte est_handicape (DEC-047 lot 3)
            'instruction_aucun' => 0,
            'instruction_prescolaire' => 1, // DEC-045 (c)
            'instruction_primaire' => 2,    // DEC-045 (b) : tous les membres
            'instruction_secondaire' => 2,  // « Moyen » ×2
            'instruction_superieur' => 0,
        ], $counters);
    }

    public function test_les_seuils_viennent_de_la_configuration(): void
    {
        config(['census.menage.enfant_age_max_exclu' => 18, 'census.menage.jeune_age_min' => 18, 'census.menage.jeune_age_max' => 24]);

        $counters = $this->service->computeCounters([
            $this->membre(['lien' => 'Chef', 'sexe' => 'M', 'age' => 30]),
            $this->membre(['lien' => 'Enfant', 'sexe' => 'M', 'age' => 17]),
            $this->membre(['lien' => 'Enfant', 'sexe' => 'F', 'age' => 20]),
        ]);

        $this->assertSame(1, $counters['nombre_enfants']);
        $this->assertSame(1, $counters['nombre_jeunes']);
    }

    public function test_aucun_compteur_devine_si_une_donnee_de_membre_manque(): void
    {
        $counters = $this->service->computeCounters([
            $this->membre(['lien' => 'Chef', 'sexe' => 'M', 'age' => 40]), // niveau du chef inconnu
            $this->membre(['lien' => 'Enfant', 'sexe' => null, 'age' => null]),
        ]);

        $this->assertSame(2, $counters['nombre_personnes']);
        $this->assertNull($counters['nombre_hommes']);
        $this->assertNull($counters['nombre_femmes']);
        $this->assertNull($counters['nombre_enfants']);
        $this->assertNull($counters['nombre_jeunes']);
        $this->assertNull($counters['nombre_handicapes']);
        $this->assertNull($counters['instruction_aucun']);
        $this->assertNull($counters['instruction_secondaire']);

        $vide = $this->service->computeCounters([]);
        $this->assertSame(array_fill_keys(HouseholdCompositionService::COUNTERS, null), $vide);
    }

    public function test_instruction_sur_tous_les_membres_si_configure(): void
    {
        config(['census.menage.instruction_portee' => 'tous']);

        $counters = $this->service->computeCounters([
            $this->membre(['lien' => 'Chef', 'sexe' => 'M', 'age' => 40, 'niveau_scolaire' => 'Supérieur']),
            $this->membre(['lien' => 'Enfant', 'sexe' => 'F', 'age' => 10, 'niveau_scolaire' => 'Primaire']),
            $this->membre(['lien' => 'Enfant', 'sexe' => 'F', 'age' => 12, 'niveau_scolaire' => 'Primaire']),
        ]);

        $this->assertSame(2, $counters['instruction_primaire']);
        $this->assertSame(1, $counters['instruction_superieur']);
    }

    public function test_age_derive_de_la_date_de_naissance(): void
    {
        $counters = $this->service->computeCounters([
            $this->membre(['lien' => 'Chef', 'sexe' => 'F', 'date_naissance' => now()->subYears(20)->subDay()->toDateString()]),
        ]);

        $this->assertSame(1, $counters['nombre_jeunes']);
        $this->assertSame(0, $counters['nombre_enfants']);
    }

    public function test_sync_membres_et_recalcul_en_base_changement_de_chef_sans_doublon(): void
    {
        $menage = $this->menage();
        $chef = $this->membre(['lien' => 'Chef', 'sexe' => 'M', 'age' => 50, 'niveau_scolaire' => 'Aucun']);
        $epouse = $this->membre(['lien' => 'Conjoint', 'sexe' => 'F', 'age' => 45, 'niveau_scolaire' => 'Primaire']);
        $enfant = $this->membre(['lien' => 'Enfant', 'sexe' => 'M', 'age' => 8, 'niveau_scolaire' => 'Primaire']);

        $this->service->syncMembers($menage, [$chef, $epouse, $enfant]);
        $counters = $this->service->recomputeCounters($menage);

        $this->assertSame(3, MembreMenage::where('recensement_id', $menage->id)->count());
        $this->assertSame(3, $menage->fresh()->nombre_personnes);
        $this->assertSame(1, $menage->fresh()->instruction_aucun);
        $this->assertSame(1, $counters['nombre_enfants']);

        // Le chef change (l'épouse devient chef, l'ancien chef devient « Conjoint »), l'enfant n'est plus listé.
        $chef['lien'] = 'Conjoint';
        $epouse['lien'] = 'Chef';
        // Nouveau chef listé en premier : sans ordonnancement, deux chefs actifs coexisteraient un instant.
        $this->service->syncMembers($menage, [$epouse, $chef]);
        $this->service->recomputeCounters($menage);

        $menage->refresh();
        $this->assertSame($epouse['id'], $menage->chef()->first()->id);
        $this->assertSame(2, $menage->nombre_personnes);
        $this->assertSame(0, $menage->nombre_enfants);
        $this->assertSame(1, $menage->instruction_primaire);
        $this->assertSame(1, $menage->instruction_aucun, 'ancien chef toujours membre (« Conjoint ») : compté (DEC-045 b)');
        $this->assertSoftDeleted('membres_menage', ['id' => $enfant['id']]);
    }

    public function test_id_de_membre_d_un_autre_menage_refuse(): void
    {
        $a = $this->menage();
        $b = $this->menage();
        $membre = $this->membre(['lien' => 'Chef', 'sexe' => 'M', 'age' => 30]);
        $this->service->syncMembers($a, [$membre]);

        $this->expectException(DuplicateRecordException::class);
        $this->service->syncMembers($b, [$membre]);
    }
}
