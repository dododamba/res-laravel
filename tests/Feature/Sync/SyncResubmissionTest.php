<?php

namespace Tests\Feature\Sync;

use App\Enums\MaisonStatut;
use App\Enums\OperateurStatut;
use App\Enums\RecensementStatut;
use App\Models\HistoriqueMaison;
use App\Models\HistoriqueOperateur;
use App\Models\HistoriqueRecensement;
use App\Models\Maison;
use App\Models\Operateur;
use App\Models\Recensement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Sync\Concerns\SyncFixtures;
use Tests\TestCase;

/**
 * SYNC-004 / DB-004 (DEC-010) — resoumission terrain d'une fiche validée/rejetée : acceptée, repasse
 * « soumis », décision précédente historisée ; l'enquêteur n'est jamais réattribué ; version +1.
 */
class SyncResubmissionTest extends TestCase
{
    use RefreshDatabase, SyncFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSyncFixtures();
    }

    public function test_menage_valide_resoumis_historise_et_repasse_soumis(): void
    {
        [, $validateur] = $this->fieldAgent('ROLE_ADMIN');
        $m = $this->menagePayload(['adresse' => 'TEST_Avant']);
        $this->syncPush($this->agentUser, ['menages' => [$m]])->assertOk();

        $rec = Recensement::withoutGlobalScopes()->find($m['uuid']);
        $this->assertSame(1, $rec->version);
        $rec->forceFill(['statut' => RecensementStatut::VALIDE, 'validateur_id' => $validateur->id])->save();
        $dateValidation = Carbon::parse('2026-12-10 09:30:00');
        $h = $rec->historiques()->create(['action' => 'valide', 'details' => ['message' => 'TEST_validation'], 'user_identifier' => 'test']);
        $h->forceFill(['created_at' => $dateValidation])->save();

        $res = $this->syncPush($this->agentUser, ['menages' => [array_merge($m, ['adresse' => 'TEST_Apres'])]])->assertOk();
        $r = $this->resultFor($res, $m['uuid']);
        $this->assertContains($r['status'], ['accepted', 'incomplete']);
        $this->assertSame('soumis', $r['server_status']);
        $this->assertSame('valide', $r['previous_status']);

        $rec->refresh();
        $this->assertSame(RecensementStatut::SOUMIS, $rec->statut);
        $this->assertSame('TEST_Apres', $rec->adresse);
        $this->assertNull($rec->validateur_id);
        $this->assertSame(2, $rec->version);
        $this->assertNotNull($rec->synced_at);

        $hist = HistoriqueRecensement::where('recensement_id', $rec->id)->where('source', 'resoumission_terrain')->sole();
        $this->assertSame('valide', $hist->statut_precedent);
        $this->assertSame('soumis', $hist->statut_nouveau);
        $this->assertSame($validateur->id, $hist->validateur_precedent_id);
        $this->assertSame($dateValidation->toDateTimeString(), $hist->date_validation_precedente->toDateTimeString());
        $this->assertSame('TEST_Avant', $hist->details['contenu_remplace']['attributs']['adresse']);
        $this->assertCount(1, $hist->details['contenu_remplace']['membres']);
    }

    public function test_operateur_et_habitat_rejetes_resoumis(): void
    {
        $op = $this->operateurPayload();
        $hab = $this->habitatPayload();
        $this->syncPush($this->agentUser, ['operateurs' => [$op], 'habitats' => [$hab]])->assertOk();
        Operateur::withoutGlobalScopes()->find($op['uuid'])->forceFill(['statut' => OperateurStatut::REJETE])->save();
        Maison::withoutGlobalScopes()->find($hab['uuid'])->forceFill(['statut' => MaisonStatut::REJETE])->save();

        $res = $this->syncPush($this->agentUser, [
            'operateurs' => [array_merge($op, ['telephone' => '0699999999'])],
            'habitats' => [array_merge($hab, ['adresse' => 'TEST_Corrigee'])],
        ])->assertOk();

        foreach ([$op['uuid'], $hab['uuid']] as $uuid) {
            $r = $this->resultFor($res, $uuid);
            $this->assertSame(['soumis', 'rejete'], [$r['server_status'], $r['previous_status']]);
        }
        $this->assertSame(OperateurStatut::SOUMIS, Operateur::withoutGlobalScopes()->find($op['uuid'])->statut);
        $this->assertSame(1, HistoriqueOperateur::where('operateur_id', $op['uuid'])->where('statut_precedent', 'rejete')->count());
        $this->assertSame(1, HistoriqueMaison::where('maison_id', $hab['uuid'])->where('statut_precedent', 'rejete')->count());
    }

    public function test_correction_d_une_fiche_soumise_sans_historique_de_resoumission(): void
    {
        $m = $this->menagePayload();
        $this->syncPush($this->agentUser, ['menages' => [$m]])->assertOk();

        $r = $this->resultFor($this->syncPush($this->agentUser, ['menages' => [array_merge($m, ['adresse' => 'TEST_Corr'])]]), $m['uuid']);
        $this->assertNull($r['previous_status']);
        $this->assertSame(0, HistoriqueRecensement::where('source', 'resoumission_terrain')->count());
        $this->assertSame(2, Recensement::withoutGlobalScopes()->find($m['uuid'])->version);
    }

    public function test_enqueteur_jamais_reattribue(): void
    {
        $m = $this->menagePayload();
        $this->syncPush($this->agentUser, ['menages' => [$m]])->assertOk();
        $owner = $this->agentUser->agent->id;

        // Un administrateur (sans restriction de périmètre) renvoie la fiche : l'enquêteur reste l'auteur.
        [$admin] = $this->fieldAgent('ROLE_ADMIN');
        $this->syncPush($admin, ['menages' => [array_merge($m, ['adresse' => 'TEST_Admin'])]])->assertOk();

        $rec = Recensement::withoutGlobalScopes()->find($m['uuid']);
        $this->assertSame('TEST_Admin', $rec->adresse);
        $this->assertSame($owner, $rec->enqueteur_id);
    }
}
