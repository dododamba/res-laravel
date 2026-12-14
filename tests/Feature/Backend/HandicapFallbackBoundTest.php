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
 * BE-038 / DEC-053 : le repli « nombre de handicapés déclaré par le ménage » (DEC-050,
 * census.menage.handicap_repli_declare) est borné par le nombre de personnes calculé.
 * Nombre déclaré > nombre de personnes → nombre_handicapes = NULL (inconnu) et fiche incomplète
 * (missing_fields contient nombre_handicapes). Jamais de plafonnement, jamais de rejet.
 * Nombre déclaré négatif ou non entier : déjà refusé en validation (erreur de champ), comportement inchangé.
 */
class HandicapFallbackBoundTest extends TestCase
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

    /** @return array<int, array<string, mixed>> deux membres sans information de handicap */
    private function deuxMembresSansHandicap(): array
    {
        return [
            ['uuid' => (string) Str::uuid(), 'nom' => 'TEST_Chef', 'prenom' => 'TEST_A', 'sexe' => 'M', 'age' => 40, 'lien' => 'Chef',
                'profession' => 'TEST_P', 'niveauScolaire' => 'Primaire'],
            ['uuid' => (string) Str::uuid(), 'nom' => 'TEST_Fils', 'prenom' => 'TEST_B', 'sexe' => 'M', 'age' => 8, 'lien' => 'Enfant',
                'niveauScolaire' => 'Primaire'],
        ];
    }

    public function test_repli_superieur_au_nombre_de_personnes_donne_null_sans_plafonnement(): void
    {
        $sansInfo = [$this->membre(['lien' => 'Chef', 'age' => 50]), $this->membre(['lien' => 'Enfant', 'age' => 5])];

        $counters = $this->service->computeCounters($sansInfo, 5);
        $this->assertSame(2, $counters['nombre_personnes']);
        $this->assertNull($counters['nombre_handicapes'], 'jamais 5 pour 2 personnes, jamais plafonné à 2');

        $this->assertNull($this->service->computeCounters($sansInfo, 3)['nombre_handicapes'], '3 > 2');
    }

    /** Contrôle négatif : un nombre déclaré dans les bornes (0 à nombre_personnes) est conservé tel quel. */
    public function test_repli_dans_les_bornes_inchange(): void
    {
        $sansInfo = [$this->membre(['lien' => 'Chef', 'age' => 50]), $this->membre(['lien' => 'Enfant', 'age' => 5])];

        $this->assertSame(0, $this->service->computeCounters($sansInfo, 0)['nombre_handicapes']);
        $this->assertSame(1, $this->service->computeCounters($sansInfo, 1)['nombre_handicapes']);
        $this->assertSame(2, $this->service->computeCounters($sansInfo, 2)['nombre_handicapes'], 'égal au nombre de personnes : accepté');
        $this->assertNull($this->service->computeCounters($sansInfo, null)['nombre_handicapes']);
    }

    /** Contrôle négatif : quand les membres portent est_handicape, seule la somme compte, le déclaré est ignoré. */
    public function test_somme_des_membres_inchangee_meme_si_le_declare_depasse(): void
    {
        $counters = $this->service->computeCounters([
            $this->membre(['lien' => 'Chef', 'age' => 50, 'est_handicape' => true]),
            $this->membre(['lien' => 'Enfant', 'age' => 5, 'est_handicape' => false]),
        ], 5);

        $this->assertSame(1, $counters['nombre_handicapes']);
    }

    public function test_sync_repli_hors_bornes_fiche_acceptee_incomplete_avec_missing_fields(): void
    {
        $this->setUpSyncFixtures();
        $besoin = BesoinPrioritaire::create(['nom' => 'TEST_Eau', 'code' => 'TEST-EAU']);
        $m = $this->menagePayload(['priorites' => [$besoin->id], 'handicap' => 5, 'members' => $this->deuxMembresSansHandicap()]);

        $r = $this->resultFor($this->syncPush($this->agentUser, ['menages' => [$m]])->assertOk(), $m['uuid']);

        $this->assertSame('incomplete', $r['status'], json_encode($r));
        $this->assertContains('nombre_handicapes', $r['missing_fields'] ?? [], json_encode($r));
        $rec = Recensement::withoutGlobalScopes()->findOrFail($m['uuid']);
        $this->assertSame(2, $rec->nombre_personnes);
        $this->assertNull($rec->nombre_handicapes);
    }

    /** Contrôle négatif : même fiche, nombre déclaré dans les bornes → acceptée, valeur conservée. */
    public function test_sync_repli_dans_les_bornes_fiche_acceptee(): void
    {
        $this->setUpSyncFixtures();
        $besoin = BesoinPrioritaire::create(['nom' => 'TEST_Eau', 'code' => 'TEST-EAU']);
        $m = $this->menagePayload(['priorites' => [$besoin->id], 'handicap' => 2, 'members' => $this->deuxMembresSansHandicap()]);

        $r = $this->resultFor($this->syncPush($this->agentUser, ['menages' => [$m]])->assertOk(), $m['uuid']);

        $this->assertSame('accepted', $r['status'], json_encode($r));
        $this->assertNotContains('nombre_handicapes', $r['missing_fields'] ?? []);
        $this->assertSame(2, Recensement::withoutGlobalScopes()->findOrFail($m['uuid'])->nombre_handicapes);
    }

    /** Négatif ou non entier : déjà refusé en validation (comportement préexistant, non modifié par BE-038). */
    public function test_sync_repli_negatif_ou_non_entier_deja_refuse_en_validation(): void
    {
        $this->setUpSyncFixtures();

        foreach ([-1, '1.5', 'abc'] as $valeur) {
            $m = $this->menagePayload(['handicap' => $valeur, 'members' => $this->deuxMembresSansHandicap()]);
            $r = $this->resultFor($this->syncPush($this->agentUser, ['menages' => [$m]])->assertOk(), $m['uuid']);

            $this->assertNotSame('accepted', $r['status'], json_encode($r));
            $this->assertNotSame('incomplete', $r['status'], json_encode($r));
            $this->assertNull(Recensement::withoutGlobalScopes()->find($m['uuid']), 'valeur '.json_encode($valeur));
        }
    }
}
