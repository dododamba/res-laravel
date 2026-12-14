<?php

namespace Tests\Feature\Verification;

use App\Enums\OperateurStatut;
use App\Models\Operateur;
use App\Models\Taxe;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Security\Concerns\CreatesSecurityActors;
use Tests\TestCase;

/**
 * BE-019 / DEC-044 / DEC-047 étape 3 — vue `fiscalite/dashboard` (a10, 475ea1e), vérifiée par a11 à la demande de a10 :
 * carte visible pour un administrateur, absente pour un non-administrateur ; résumé affiché UNIQUEMENT depuis la
 * session serveur ; erreur de validation accessible ; libellé de repli (échappé) pour une clé de résumé inconnue.
 * Rendu HTML serveur uniquement : la modale de confirmation (JavaScript) n'est PAS exécutée ici (NON VÉRIFIÉ, Playwright).
 */
class FiscalDashboardAssessmentViewTest extends TestCase
{
    use CreatesSecurityActors, RefreshDatabase;

    private const PAGE = '/fiscalite/dashboard';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::create(2026, 12, 14, 10));
        $this->admin = $this->makeUser('ROLE_ADMIN');
        Taxe::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'code' => 'PAT-COMM', 'nom' => 'TEST_Patente',
            'montant' => 50000, 'mode_calcul' => 'fixe', 'periodicite' => 'annuelle', 'actif' => true, 'ordre' => 1,
        ]);
        Operateur::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'nom_commercial' => 'TEST_Boutique', 'effectif_total' => 1,
            'statut' => OperateurStatut::VALIDE,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** HTML de la carte « Créances de l'exercice » seule (jusqu'à la modale). */
    private function card(string $html): string
    {
        $debut = strpos($html, 'id="kt_creances_annuelles"');
        $fin = strpos($html, 'id="modal_creances_annuelles"');
        $this->assertNotFalse($debut, 'carte absente');
        $this->assertNotFalse($fin, 'modale absente');

        return substr($html, $debut, $fin - $debut);
    }

    /** @return array<int, string> valeurs des <option> du sélecteur d'exercice de la carte */
    private function cardOptions(string $html): array
    {
        preg_match_all('/<option value="([^"]*)"/', $this->card($html), $m);

        return $m[1];
    }

    private function resume(array $override = []): array
    {
        return array_replace_recursive([
            'annee_fiscale' => 2027, 'taxes_actives' => 3, 'operateurs_examines' => 1234, 'creees' => 4567, 'deja_presentes' => 89,
            'ignorees' => ['operateur_brouillon' => 2, 'operateur_archive' => 0],
        ], $override);
    }

    public function test_carte_visible_pour_un_administrateur_avec_exercices_autorises(): void
    {
        foreach (['ROLE_ADMIN', 'ROLE_SUPER_ADMIN'] as $slug) {
            $this->resetAuth();
            $res = $this->actingAs($slug === 'ROLE_ADMIN' ? $this->admin : $this->makeUser($slug))->get(self::PAGE)->assertOk();

            $res->assertSee('id="kt_creances_annuelles"', false)
                ->assertSee('action="'.route('fiscalite.creances-annuelles.store').'"', false)
                ->assertSee('name="_token"', false)
                ->assertSee('Créer les créances de l\'exercice', false)
                ->assertSee('id="modal_creances_annuelles"', false)
                ->assertDontSee('id="creances_annuelles_resume"', false); // aucun résumé sans session
            // Options du sélecteur de la carte (la page contient d'autres sélecteurs d'année : on isole la carte).
            $this->assertSame(['2026', '2027'], $this->cardOptions($res->getContent()), $slug);
            // Exercice proposé par défaut : le suivant (N+1).
            $this->assertMatchesRegularExpression('/<option value="2027"\s+selected>/', $this->card($res->getContent()), $slug);
        }
    }

    public function test_carte_absente_pour_un_non_administrateur_meme_avec_un_resume_en_session(): void
    {
        foreach (['ROLE_SUPERVISEUR', 'ROLE_AGENT_FISCAL', 'ROLE_ENQUETEUR'] as $slug) {
            $this->resetAuth();
            $res = $this->actingAs($this->makeUser($slug))
                ->withSession(['creances_annuelles' => $this->resume()])
                ->get(self::PAGE);

            $res->assertOk() // le tableau de bord lui-même reste accessible (hors périmètre de ce test)
                ->assertDontSee('kt_creances_annuelles', false)
                ->assertDontSee('form_creances_annuelles', false)
                ->assertDontSee('fiscalite/creances-annuelles', false)
                ->assertDontSee('Créances de l\'exercice', false)
                ->assertDontSee('creances_annuelles_resume', false);
        }
    }

    public function test_resume_affiche_uniquement_depuis_la_session_serveur(): void
    {
        // Paramètres de requête forgés : jamais affichés.
        $this->actingAs($this->admin)
            ->get(self::PAGE.'?creances_annuelles[creees]=999999&creances_annuelles[annee_fiscale]=2099')
            ->assertOk()
            ->assertDontSee('creances_annuelles_resume', false)
            ->assertDontSee('2099')
            ->assertDontSee('999 999');

        // Résumé posé par le serveur (session) : affiché, nombres formatés.
        $this->actingAs($this->admin)->withSession(['creances_annuelles' => $this->resume()])->get(self::PAGE)
            ->assertOk()
            ->assertSee('id="creances_annuelles_resume"', false)
            ->assertSee('role="status"', false)
            ->assertSee('Résultat pour l\'exercice 2027', false)
            ->assertSee('4 567')
            ->assertSee('1 234')
            ->assertSee('Opérateurs encore en brouillon', false);

        // Résumé non tableau en session (valeur corrompue) : ignoré sans erreur.
        $this->actingAs($this->admin)->withSession(['creances_annuelles' => 'TEST_<b>chaine</b>'])->get(self::PAGE)
            ->assertOk()
            ->assertDontSee('creances_annuelles_resume', false);
    }

    public function test_parcours_reel_post_puis_redirection_affiche_le_resume(): void
    {
        $this->actingAs($this->admin)->from(self::PAGE)->post('/fiscalite/creances-annuelles', ['annee_fiscale' => 2027])
            ->assertRedirect(self::PAGE);

        $this->actingAs($this->admin)->get(self::PAGE)
            ->assertOk()
            ->assertSee('Exercice 2027 : 1 créance(s) créée(s), 0 déjà présente(s), 0 opérateur(s) sans taxe applicable.', false)
            ->assertSee('id="creances_annuelles_resume"', false)
            ->assertSee('Résultat pour l\'exercice 2027', false);

        // Le résumé est un flash : il disparaît à l'affichage suivant.
        $this->actingAs($this->admin)->get(self::PAGE)->assertOk()->assertDontSee('creances_annuelles_resume', false);
    }

    public function test_erreur_de_validation_affichee_et_accessible(): void
    {
        $this->actingAs($this->admin)->from(self::PAGE)->post('/fiscalite/creances-annuelles', ['annee_fiscale' => 2025])
            ->assertRedirect(self::PAGE)
            ->assertSessionHasErrors('annee_fiscale');

        $res = $this->actingAs($this->admin)->get(self::PAGE)->assertOk();
        $res->assertSee('id="creances_annee_fiscale_erreur"', false)
            ->assertSee('role="alert"', false)
            ->assertSee('aria-invalid="true"', false)
            ->assertSee('aria-describedby="creances_annee_fiscale_erreur"', false)
            ->assertSee('Exercice non autorisé', false)
            ->assertDontSee('id="creances_annuelles_resume"', false);
        // old('annee_fiscale') = 2025 n'est pas une option : aucune option fantôme n'est ajoutée à la carte.
        $this->assertSame(['2026', '2027'], $this->cardOptions($res->getContent()));
    }

    public function test_libelle_de_repli_pour_une_cle_inconnue_et_echappement(): void
    {
        $resume = $this->resume(['ignorees' => [
            'TEST_nouveau_motif' => 7,
            '<script>alert(1)</script>' => 1,
        ]]);

        $res = $this->actingAs($this->admin)->withSession(['creances_annuelles' => $resume])->get(self::PAGE)->assertOk();

        $res->assertSee('Autre motif non traité (TEST nouveau motif)', false)
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertSee('Non traités');
    }
}
