<?php

namespace Tests\Feature\Backend;

use App\Models\Campagne;
use App\Models\Maison;
use App\Models\Operateur;
use App\Models\Parameters\Carre;
use App\Models\Parameters\CategorieOperateur;
use App\Models\Parameters\Quartier;
use App\Models\Recensement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\Concerns\CreatesFieldAgents;
use Tests\TestCase;

/** FORM-001 : back-office, mêmes règles que le mobile (facultatifs vides acceptés, cohérence contrôlée). */
class FormSimplificationWebTest extends TestCase
{
    use CreatesFieldAgents;
    use RefreshDatabase;

    private const MODELES = ['maison' => Maison::class, 'recensement' => Recensement::class, 'operateur' => Operateur::class];

    private const FACULTATIFS = [
        'maison' => ['adresse', 'numero_porte', 'carre_id', 'nombre_hommes', 'nombre_femmes', 'nombre_enfants'],
        'recensement' => ['adresse', 'chefAge', 'chefTelephone', 'carre_id', 'numeroPorte', 'nombrePersonnes', 'nombreHommes', 'nombreFemmes', 'nombreEnfants',
            'nombreJeunes', 'nombreHandicapes', 'instructionAucun', 'instructionPrimaire', 'instructionSecondaire', 'instructionSuperieur'],
        'operateur' => ['adresse', 'nom_entreprise', 'telephone', 'carre_id', 'effectif_hommes', 'effectif_femmes', 'effectif_permanents', 'effectif_temporaires'],
    ];

    private User $admin;

    private Quartier $q;

    private Carre $c;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->makeUser('ROLE_ADMIN');
        $this->q = $this->quartier('WEB_Q');
        $this->c = $this->carre($this->q, 'WEB_C');
    }

    /** Ce que le navigateur envoie : les facultatifs laissés vides partent en chaîne vide. */
    private function formulaire(string $type, array $extra = []): array
    {
        $obligatoires = match ($type) {
            'maison' => ['quartier_id' => $this->q->id],
            'recensement' => ['chefNom' => 'TEST_N', 'chefPrenom' => 'TEST_P', 'chefSexe' => 'F', 'quartier_id' => $this->q->id],
            'operateur' => ['nom_commercial' => 'TEST_Op', 'promoteur_nom' => 'TEST_N', 'promoteur_prenom' => 'TEST_P', 'quartier_id' => $this->q->id, 'effectif_total' => 2,
                'categorie_id' => CategorieOperateur::firstOrCreate(['code' => 'TEST-CAT'], ['nom' => 'TEST_Cat', 'slug' => 'test-cat'])->id,
                'campagne_id' => Campagne::firstOrCreate(['slug' => 'test-camp'], ['uuid' => (string) Str::uuid(), 'nom' => 'TEST_Camp'])->id],
        };

        return $extra + $obligatoires + array_fill_keys(self::FACULTATIFS[$type], '');
    }

    public static function types(): array
    {
        return [['maison'], ['recensement'], ['operateur']];
    }

    #[DataProvider('types')]
    public function test_creation_puis_modification_facultatifs_vides(string $type): void
    {
        $this->actingAs($this->admin)->post("/$type", $this->formulaire($type))->assertSessionHasNoErrors()->assertRedirect();
        $fiche = self::MODELES[$type]::query()->withoutGlobalScopes()->sole();
        $this->assertSame([$this->q->id, null], [$fiche->quartier_id, $fiche->carre_id]);
        $this->get("/$type/{$fiche->id}")->assertOk();
        $this->get("/$type")->assertOk();
        $this->assertNull($fiche->adresse);
        if ($type !== 'operateur') {
            $this->get("/$type/{$fiche->id}")->assertSeeText('on renseignée', false);
        }

        // Renseigner le carré, puis le retirer : le retrait est bien enregistré.
        $this->put("/$type/{$fiche->id}", $this->formulaire($type, ['carre_id' => $this->c->id]))->assertSessionHasNoErrors();
        $this->assertSame($this->c->id, $fiche->refresh()->carre_id);
        $this->put("/$type/{$fiche->id}", $this->formulaire($type))->assertSessionHasNoErrors();
        $this->assertNull($fiche->refresh()->carre_id);
    }

    #[DataProvider('types')]
    public function test_carre_hors_quartier_et_quartier_absent_refuses(string $type): void
    {
        $ailleurs = $this->carre($this->quartier('WEB_Q2'), 'WEB_C2');
        $this->actingAs($this->admin)->post("/$type", $this->formulaire($type, ['carre_id' => $ailleurs->id]))->assertSessionHasErrors('carre_id');
        $this->post("/$type", $this->formulaire($type, ['quartier_id' => '']))->assertSessionHasErrors('quartier_id');
        $this->assertSame(0, self::MODELES[$type]::query()->withoutGlobalScopes()->count());
    }

    public function test_telephone_facultatif_mais_controle(): void
    {
        foreach (['recensement' => 'chefTelephone', 'operateur' => 'telephone'] as $type => $champ) {
            $this->actingAs($this->admin)->post("/$type", $this->formulaire($type, [$champ => '12']))->assertSessionHasErrors($champ);
            $this->post("/$type", $this->formulaire($type, [$champ => '+235 66 12 34 56']))->assertSessionHasNoErrors();
        }
    }

    public function test_incoherence_des_compteurs_toujours_refusee(): void
    {
        $this->actingAs($this->admin)
            ->post('/recensement', $this->formulaire('recensement', ['nombrePersonnes' => 3, 'nombreHommes' => 1, 'nombreFemmes' => 1]))
            ->assertSessionHasErrors();
        $this->post('/operateur', $this->formulaire('operateur', ['effectif_hommes' => 5, 'effectif_femmes' => 1]))->assertSessionHasErrors('effectif_total');
    }

    #[DataProvider('types')]
    public function test_formulaires_affiches_sans_required_sur_les_facultatifs(string $type): void
    {
        $this->actingAs($this->admin)->post("/$type", $this->formulaire($type));
        $id = self::MODELES[$type]::query()->withoutGlobalScopes()->sole()->id;
        foreach (["/$type/create", "/$type/$id/edit"] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            foreach (self::FACULTATIFS[$type] as $champ) {
                $this->assertMatchesRegularExpression('/<(input|select)\b[^>]*name="'.$champ.'"[^>]*>/', $html, "$url $champ présent");
                $this->assertDoesNotMatchRegularExpression('/<(input|select)\b[^>]*name="'.$champ.'"[^>]*\srequired/', $html, "$url $champ");
            }
            $this->assertMatchesRegularExpression('/<select\b[^>]*name="quartier_id"[^>]*\srequired/', $html);
        }
    }
}
