<?php

namespace Tests\Feature\Sync;

use App\Models\Maison;
use App\Models\MembreMenage;
use App\Models\Operateur;
use App\Models\Parameters\BesoinPrioritaire;
use App\Models\Parameters\CategorieActivite;
use App\Models\Parameters\CategorieOperateur;
use App\Models\Parameters\Secteur;
use App\Models\Parameters\TypeBatiment;
use App\Models\Recensement;
use App\Models\User;
use App\Services\AgentScopeService;
use App\Services\StatisticsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Sync\Concerns\SyncFixtures;
use Tests\TestCase;

/**
 * FORM-001 : formulaires simplifiés (FORM_SIMPLIFICATION/02_VALIDATION_MATRIX.md), de bout en bout par /sync.
 * L'enquêteur `$this->terrain` est affecté à tout le quartier Q (le carré lui est facultatif).
 */
class FormSimplificationSyncTest extends TestCase
{
    use RefreshDatabase;
    use SyncFixtures;

    private User $terrain;

    private CategorieOperateur $categorie;

    private TypeBatiment $type;

    private CategorieActivite $usage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSyncFixtures();
        [$this->terrain] = $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $this->q]]);
        $this->categorie = CategorieOperateur::create(['nom' => 'TEST_Formel', 'code' => 'TEST-FORMEL']);
        $this->type = TypeBatiment::create(['nom' => 'TEST_Villa', 'code' => 'TEST-VILLA']);
        $this->usage = CategorieActivite::create(['nom' => 'TEST_Residentiel', 'code' => 'TEST-RES']);
    }

    /** Champs obligatoires seulement. */
    private function minimal(string $type): array
    {
        return ['uuid' => (string) Str::uuid(), 'quartierId' => $this->q->id] + match ($type) {
            'habitats' => ['typeHabitation' => $this->type->id, 'usage' => $this->usage->id],
            'menages' => ['members' => [
                ['uuid' => (string) Str::uuid(), 'nom' => 'TEST_Chef', 'prenom' => 'TEST_P', 'sexe' => 'F', 'lien' => 'Chef'],
                ['uuid' => (string) Str::uuid(), 'nom' => 'TEST_Enfant', 'prenom' => 'TEST_E', 'sexe' => 'M', 'lien' => 'Enfant'],
            ]],
            'operateurs' => ['nomCommercial' => 'TEST_Op '.Str::random(6), 'promoteur' => 'TEST_Prenom TEST_Nom', 'categorie_id' => $this->categorie->id, 'effectif' => 2],
        };
    }

    /** Champs facultatifs de chaque formulaire : clé mobile => colonne. */
    private const FACULTATIFS = [
        'habitats' => ['adresse' => 'adresse', 'carreId' => 'carre_id', 'numeroPorte' => 'numero_porte', 'statutFoncier' => 'statut_foncier_id', 'accesEau' => 'source_eau_id',
            'accesElectricite' => 'source_energie_id', 'accesAssainissement' => 'assainissement_id', 'gestionDechets' => 'gestion_dechet_id', 'proprietaireTelephone' => 'proprietaire_telephone'],
        'menages' => ['adresse' => 'adresse', 'carreId' => 'carre_id', 'secteur_id' => 'secteur_id', 'numeroPorte' => 'numero_porte', 'telephonePrincipal' => 'chef_telephone', 'telephoneSecondaire' => 'chef_telephone2', 'observations' => 'observations'],
        'operateurs' => ['adresse' => 'adresse', 'carreId' => 'carre_id', 'secteur_id' => 'secteur_id', 'telephone' => 'telephone', 'email' => 'email', 'rccm' => 'rccm', 'nif' => 'nif', 'raisonSociale' => 'nom_entreprise', 'dateCreation' => 'date_creation_activite'],
    ];

    private const MODELES = ['habitats' => Maison::class, 'menages' => Recensement::class, 'operateurs' => Operateur::class];

    private function push(string $type, array $fiche, ?User $user = null): array
    {
        return $this->resultFor($this->syncPush($user ?? $this->terrain, [$type => [$fiche]])->assertOk(), $fiche['uuid']);
    }

    private function fiche(string $type, array $payload): Recensement|Maison|Operateur
    {
        return self::MODELES[$type]::query()->withoutGlobalScopes()->findOrFail($payload['uuid']);
    }

    public static function formulaires(): array
    {
        return ['habitat' => ['habitats'], 'ménage' => ['menages'], 'opérateur' => ['operateurs']];
    }

    // ------------------------------------------------------------------ création

    #[DataProvider('formulaires')]
    public function test_champs_obligatoires_seuls_fiche_acceptee_et_complete(string $type): void
    {
        $m = $this->minimal($type);
        $r = $this->push($type, $m);

        $this->assertSame('accepted', $r['status'], json_encode($r));
        $this->assertSame([], $r['missing_fields']);
        $fiche = $this->fiche($type, $m);
        $this->assertSame($this->q->id, $fiche->quartier_id);
        $this->assertFalse($fiche->est_incomplet);
        foreach (self::FACULTATIFS[$type] as $colonne) {
            $this->assertNull($fiche->$colonne, "$colonne : aucune valeur inventée");
        }
    }

    #[DataProvider('formulaires')]
    public function test_facultatifs_transmis_vides_ou_null_acceptes(string $type): void
    {
        foreach (['', null] as $vide) {
            $m = array_merge($this->minimal($type), array_fill_keys(array_keys(self::FACULTATIFS[$type]), $vide));
            $r = $this->push($type, $m);
            $this->assertSame('accepted', $r['status'], json_encode($r));
            foreach (self::FACULTATIFS[$type] as $colonne) {
                $this->assertNull($this->fiche($type, $m)->$colonne, $colonne);
            }
        }
    }

    #[DataProvider('formulaires')]
    public function test_champ_obligatoire_absent_signale_ou_refuse(string $type): void
    {
        [$cle, $signale] = ['habitats' => ['usage', 'usage_principal_id'], 'menages' => ['members', 'chef'], 'operateurs' => ['effectif', 'effectif_total']][$type];
        $incomplet = $this->minimal($type);
        unset($incomplet[$cle]);
        $r = $this->push($type, $incomplet);
        $this->assertSame('incomplete', $r['status']);
        $this->assertContains($signale, $r['missing_fields']);
        $this->assertNotContains('adresse', $r['missing_fields'], 'DEC-085 : adresse facultative');

        $sansQuartier = $this->minimal($type);
        unset($sansQuartier['quartierId']);
        $r = $this->push($type, $sansQuartier);
        $this->assertSame(['rejected', 'validation'], [$r['status'], $r['reason']]);
        $this->assertArrayHasKey('quartier_id', $r['errors']);
        $this->assertNull(self::MODELES[$type]::query()->withoutGlobalScopes()->find($sansQuartier['uuid']));
    }

    public function test_telephones_renseignes_controles_dans_les_trois_formulaires(): void
    {
        $cles = ['menages' => ['telephonePrincipal' => 'chef_telephone', 'telephoneSecondaire' => 'chef_telephone2'],
            'operateurs' => ['telephone' => 'telephone'], 'habitats' => ['proprietaireTelephone' => 'proprietaire_telephone']];
        foreach ($cles as $type => $champs) {
            foreach ($champs as $cle => $colonne) {
                foreach (['66123456', '+235 66 12 34 56', '00235-66.12.34.56'] as $bon) {
                    $m = $this->minimal($type) + [$cle => $bon];
                    $this->assertSame('accepted', $this->push($type, $m)['status'], "$cle = $bon");
                    $this->assertSame($bon, $this->fiche($type, $m)->$colonne);
                }
                foreach (['123', 'abcdefgh', '66 12 34 5', '1234567890123456', '66123456 poste A'] as $mauvais) {
                    $m = $this->minimal($type) + [$cle => $mauvais];
                    $r = $this->push($type, $m);
                    $this->assertSame(['rejected', 'validation'], [$r['status'], $r['reason']], "$cle = $mauvais");
                    $this->assertArrayHasKey($colonne, $r['errors']);
                    $this->assertNull(self::MODELES[$type]::query()->withoutGlobalScopes()->find($m['uuid']));
                }
            }
        }
    }

    // ------------------------------------------------------------------ géographie

    #[DataProvider('formulaires')]
    public function test_geographie_renseignee_doit_etre_coherente(string $type): void
    {
        $autreQ = $this->quartier('FORM_AUTRE');
        $autreC = $this->carre($autreQ, 'FORM_AUTRE_C');

        $bon = $this->minimal($type) + ['carreId' => $this->c->id];
        $this->assertSame('accepted', $this->push($type, $bon)['status']);
        $this->assertSame($this->c->id, $this->fiche($type, $bon)->carre_id);

        foreach ([$autreC->id, (string) Str::uuid()] as $carre) {
            $r = $this->push($type, $this->minimal($type) + ['carreId' => $carre]);
            $this->assertSame(['rejected', 'validation'], [$r['status'], $r['reason']]);
            $this->assertArrayHasKey('carre_id', $r['errors']);
        }

        if ($type === 'habitats') {
            return; // l'habitat n'a pas de secteur
        }
        $secteur = Secteur::create(['nom' => 'TEST_S', 'code' => 'TEST-S', 'carre_id' => $this->c->id]);
        $secteurAilleurs = Secteur::create(['nom' => 'TEST_SA', 'code' => 'TEST-SA', 'carre_id' => $autreC->id]);
        $secteurVoisin = Secteur::create(['nom' => 'TEST_SV', 'code' => 'TEST-SV', 'carre_id' => $this->carre($this->q, 'FORM_VOISIN')->id]);
        $secteurLibre = Secteur::create(['nom' => 'TEST_SL', 'code' => 'TEST-SL']);

        // Secteur sans carré : accepté s'il est dans le quartier, sans inventer le carré.
        $m = $this->minimal($type) + ['secteur_id' => $secteur->id];
        $this->assertSame('accepted', $this->push($type, $m)['status']);
        $this->assertSame([$secteur->id, null], [$this->fiche($type, $m)->secteur_id, $this->fiche($type, $m)->carre_id]);
        $this->assertSame('accepted', $this->push($type, $this->minimal($type) + ['secteur_id' => $secteurLibre->id])['status']);

        foreach ([['secteur_id' => $secteurAilleurs->id], ['secteur_id' => $secteurVoisin->id, 'carreId' => $this->c->id]] as $incoherent) {
            $r = $this->push($type, $this->minimal($type) + $incoherent);
            $this->assertSame(['rejected', 'validation'], [$r['status'], $r['reason']]);
            $this->assertArrayHasKey('secteur_id', $r['errors']);
        }
    }

    #[DataProvider('formulaires')]
    public function test_agent_limite_a_un_carre_doit_l_indiquer(string $type): void
    {
        $r = $this->push($type, $this->minimal($type), $this->agentUser);
        $this->assertSame(['rejected', 'validation'], [$r['status'], $r['reason']]);
        $this->assertArrayHasKey('carre_id', $r['errors']);
        $this->assertSame('accepted', $this->push($type, $this->minimal($type) + ['carreId' => $this->c->id], $this->agentUser)['status']);
    }

    #[DataProvider('formulaires')]
    public function test_agent_d_un_autre_quartier_refuse_sans_carre(string $type): void
    {
        [$etranger] = $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $this->quartier('FORM_ETRANGER')]]);
        $r = $this->push($type, $this->minimal($type), $etranger);
        $this->assertSame(['rejected', 'out_of_scope'], [$r['status'], $r['reason']]);
    }

    // ------------------------------------------------------------------ modification

    #[DataProvider('formulaires')]
    public function test_modification_champ_absent_conserve_champ_vide_efface(string $type): void
    {
        $tel = ['habitats' => ['proprietaireTelephone', 'proprietaire_telephone'], 'menages' => ['telephonePrincipal', 'chef_telephone'], 'operateurs' => ['telephone', 'telephone']][$type];
        $m = $this->minimal($type) + ['carreId' => $this->c->id, $tel[0] => '66123456'];
        $this->assertSame('accepted', $this->push($type, $m)['status']);
        // Complété ensuite au back-office : le mobile n'envoie pas cette colonne.
        self::MODELES[$type]::query()->withoutGlobalScopes()->whereKey($m['uuid'])->update(['numero_porte' => 'TEST_BO']);

        $partiel = array_diff_key($m, [$tel[0] => 1, 'carreId' => 1]);
        $partiel['adresse'] = 'TEST_Rue modifiée';
        $this->assertSame('accepted', $this->push($type, $partiel)['status']);
        $f = $this->fiche($type, $m);
        $this->assertSame(['TEST_Rue modifiée', '66123456', $this->c->id, 'TEST_BO'], [$f->adresse, $f->{$tel[1]}, $f->carre_id, $f->numero_porte]);

        $efface = [$tel[0] => null, 'carreId' => ''] + $m;
        $this->assertSame('accepted', $this->push($type, $efface)['status']);
        $f = $this->fiche($type, $m);
        $this->assertSame([null, null, 'TEST_BO', $this->q->id], [$f->{$tel[1]}, $f->carre_id, $f->numero_porte, $f->quartier_id]);

        $invalide = [$tel[0] => '12'] + $m;
        $this->assertSame('rejected', $this->push($type, $invalide)['status']);
        $this->assertNull($this->fiche($type, $m)->{$tel[1]}, 'refus : fiche inchangée');
    }

    #[DataProvider('formulaires')]
    public function test_changement_de_quartier_n_embarque_pas_l_ancien_carre(string $type): void
    {
        $q2 = $this->quartier('FORM_Q2');
        [$deuxQuartiers] = $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $this->q], ['quartier' => $q2]]);
        $m = $this->minimal($type) + ['carreId' => $this->c->id];
        $this->assertSame('accepted', $this->push($type, $m, $deuxQuartiers)['status']);

        $deplace = ['quartierId' => $q2->id] + array_diff_key($m, ['carreId' => 1]);
        $this->assertSame('accepted', $this->push($type, $deplace, $deuxQuartiers)['status']);
        $f = $this->fiche($type, $m);
        $this->assertSame([$q2->id, null], [$f->quartier_id, $f->carre_id]);
    }

    public function test_modification_menage_besoins_absents_conserves_vides_effaces(): void
    {
        $besoin = BesoinPrioritaire::create(['nom' => 'TEST_Eau', 'code' => 'TEST-EAU']);
        $m = $this->minimal('menages') + ['priorites' => [$besoin->id]];
        $this->push('menages', $m);

        $this->push('menages', ['adresse' => 'TEST_A2'] + array_diff_key($m, ['priorites' => 1]));
        $this->assertSame([$besoin->id], $this->fiche('menages', $m)->priorites()->pluck('besoins_prioritaires.id')->all());

        $this->push('menages', ['priorites' => []] + $m);
        $this->assertSame(0, $this->fiche('menages', $m)->priorites()->count());
    }

    /** Fiche antérieure (sans quartier enregistré) modifiée par le nouveau mobile. */
    public function test_ancien_habitat_avec_carre_seul_reste_modifiable(): void
    {
        $m = $this->minimal('habitats') + ['carreId' => $this->c->id];
        $this->push('habitats', $m);
        Maison::query()->withoutGlobalScopes()->whereKey($m['uuid'])->update(['quartier_id' => null]);

        $this->assertSame('accepted', $this->push('habitats', ['adresse' => 'TEST_Nouvelle'] + $m)['status']);
        $this->assertSame([$this->q->id, $this->c->id, 'TEST_Nouvelle'],
            [$this->fiche('habitats', $m)->quartier_id, $this->fiche('habitats', $m)->carre_id, $this->fiche('habitats', $m)->adresse]);
    }

    public function test_membres_sans_age_compteurs_inconnus_jamais_inventes(): void
    {
        $m = $this->minimal('menages');
        $this->push('menages', $m);
        $f = $this->fiche('menages', $m);
        $this->assertSame([2, 1, 1], [$f->nombre_personnes, $f->nombre_hommes, $f->nombre_femmes]);
        $this->assertNull($f->chef_age);
        $this->assertNull($f->nombre_enfants);
        $this->assertNull($f->nombre_handicapes);
        $this->assertSame(2, MembreMenage::where('recensement_id', $f->id)->whereNull('age')->count());
    }

    /** Corps exact du mobile : `chefAge` absent (jamais saisi), `members[0].age` à null. */
    public function test_age_du_chef_complete_au_back_office_conserve_sauf_effacement(): void
    {
        $m = $this->minimal('menages');
        $m['members'][0]['age'] = null;
        $this->push('menages', $m);
        Recensement::query()->withoutGlobalScopes()->whereKey($m['uuid'])->update(['chef_age' => 47]);

        $this->assertSame('accepted', $this->push('menages', ['adresse' => 'TEST_B2'] + $m)['status']);
        $this->assertSame(47, $this->fiche('menages', $m)->chef_age);

        // champsEffaces : suivi local du mobile, ignoré par le serveur.
        $this->assertSame('accepted', $this->push('menages', ['chefAge' => null, 'champsEffaces' => ['chefAge']] + $m)['status']);
        $this->assertNull($this->fiche('menages', $m)->chef_age);
    }

    public function test_modification_sans_liste_de_membres_les_conserve(): void
    {
        $m = $this->minimal('menages');
        $this->push('menages', $m);
        $r = $this->push('menages', ['adresse' => 'TEST_C2'] + array_diff_key($m, ['members' => 1]));

        $this->assertSame('accepted', $r['status'], json_encode($r));
        $f = $this->fiche('menages', $m);
        $this->assertSame(['TEST_C2', 'TEST_Chef', 'F', 2], [$f->adresse, $f->chef_nom, $f->chef_sexe, $f->nombre_personnes]);
        $this->assertSame(2, MembreMenage::where('recensement_id', $f->id)->count());
    }

    public function test_compteurs_completes_au_back_office_conserves_si_la_composition_ne_change_pas(): void
    {
        $m = $this->minimal('menages');
        $this->push('menages', $m);
        Recensement::query()->withoutGlobalScopes()->whereKey($m['uuid'])->update(['nombre_enfants' => 1, 'nombre_handicapes' => 1]);

        $this->push('menages', ['adresse' => 'TEST_D2'] + $m);
        $this->assertSame([1, 1], [$this->fiche('menages', $m)->nombre_enfants, $this->fiche('menages', $m)->nombre_handicapes]);

        // Composition modifiée : l'ancien compteur ne vaut plus rien, il redevient inconnu.
        $m['members'][] = ['uuid' => (string) Str::uuid(), 'nom' => 'TEST_Bebe', 'prenom' => 'TEST_B', 'sexe' => 'F', 'lien' => 'Enfant'];
        $this->push('menages', $m);
        $this->assertSame([3, null], [$this->fiche('menages', $m)->nombre_personnes, $this->fiche('menages', $m)->nombre_enfants]);
    }

    #[DataProvider('formulaires')]
    public function test_fiche_sans_carre_completable_par_son_auteur_devenu_limite_a_un_carre(string $type): void
    {
        [$auteur, $agent] = $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $this->q]]);
        $m = $this->minimal($type);
        $this->assertSame('accepted', $this->push($type, $m, $auteur)['status']);
        $agent->affectations()->update(['carre_id' => $this->c->id]);
        $this->app->forgetScopedInstances();
        $auteur = User::findOrFail($auteur->id);

        $voisin = $this->carre($this->q, 'FORM_NON_AFFECTE');
        $this->assertSame('rejected', $this->push($type, $m + ['carreId' => $voisin->id], $auteur)['status'], 'carré non affecté');
        $this->assertSame('rejected', $this->push($type, ['adresse' => 'TEST_E1'] + $m, $auteur)['status'], 'sans carré');
        $this->assertSame('accepted', $this->push($type, $m + ['carreId' => $this->c->id], $auteur)['status']);
        $this->assertSame($this->c->id, $this->fiche($type, $m)->carre_id);

        // Un autre agent du même carré ne peut toujours pas toucher à une fiche sans carré qui n'est pas la sienne.
        $autre = $this->minimal($type);
        $this->push($type, $autre);
        $this->assertContains($this->push($type, $autre + ['carreId' => $this->c->id], $this->agentUser)['status'], ['rejected', 'conflict']);
        $this->assertNull($this->fiche($type, $autre)->carre_id);
    }

    public function test_telephone_de_membre_controle(): void
    {
        $m = $this->minimal('menages');
        $m['members'][1]['telephone'] = '12';
        $r = $this->push('menages', $m);
        $this->assertSame('rejected', $r['status']);
        $this->assertArrayHasKey('members.1.telephone', $r['errors']);
    }

    // ------------------------------------------------------------------ lecture des fiches sans carré

    public function test_habitat_sans_carre_visible_recherchable_et_compte_dans_son_quartier(): void
    {
        $m = $this->minimal('habitats');
        $this->push('habitats', $m);
        [$etranger] = $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $this->quartier('FORM_ETRANGER')]]);

        $this->resetAuth();
        $res = $this->actingAs($this->terrain, 'sanctum')->getJson('/api/v1/search?type=habitat&quartier_id='.$this->q->id)->assertOk();
        $this->assertStringContainsString($m['uuid'], $res->getContent());
        $this->assertStringContainsString($this->q->nom, $res->getContent());

        $this->resetAuth();
        $this->actingAs($etranger, 'sanctum')->getJson('/api/v1/search?type=habitat&quartier_id='.$this->q->id)->assertForbidden();

        // Le scope global est inactif en console (PHPUnit) : on vérifie la règle de périmètre elle-même.
        // Lecture = quartier entier, même pour l'agent d'un seul carré (règle existante, identique aux ménages).
        foreach ([[$this->terrain, true], [$etranger, false], [$this->agentUser, true]] as $i => [$user, $visible]) {
            $q = Maison::query()->withoutGlobalScopes();
            app(AgentScopeService::class)->applyScope($q, Maison::class, $user);
            $this->assertSame($visible, $q->whereKey($m['uuid'])->exists(), "agent $i");
        }

        $admin = $this->makeUser('ROLE_ADMIN');
        $stats = app(StatisticsService::class);
        $ligne = collect($stats->getQuartierStats($admin, $this->q->id)['items'])->firstWhere('id', $this->q->id);
        $this->assertSame(1, $ligne['habitats']);
        $this->assertSame(1, $stats->getCarreStats($this->q->id, $admin)['sans_carre']['habitats']);
    }
}
