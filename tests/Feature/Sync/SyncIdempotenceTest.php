<?php

namespace Tests\Feature\Sync;

use App\Enums\RecensementStatut;
use App\Models\HistoriqueRecensement;
use App\Models\Maison;
use App\Models\MembreMenage;
use App\Models\Recensement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Sync\Concerns\SyncFixtures;
use Tests\TestCase;

/**
 * SYNC-005 — rejeu idempotent par uuid : même contenu → même résultat sans écriture ; médias jamais
 * ré-attachés ; nom technique stable ; fiche archivée ou uuid d'un autre type → conflit explicite.
 */
class SyncIdempotenceTest extends TestCase
{
    use RefreshDatabase, SyncFixtures;

    private const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->setUpSyncFixtures();
    }

    public function test_meme_lot_renvoye_deux_fois_aucun_doublon_ni_ecriture(): void
    {
        $m = $this->menagePayload(['members' => [
            ['uuid' => (string) Str::uuid(), 'nom' => 'TEST_Chef', 'lien' => 'Chef', 'sexe' => 'M', 'age' => 50],
            ['uuid' => (string) Str::uuid(), 'nom' => 'TEST_Fils', 'lien' => 'Enfant', 'sexe' => 'M', 'age' => 10],
        ]]);
        $h = $this->habitatPayload(['documents' => [['type' => 'facade', 'label' => 'Façade', 'base64' => self::PNG]]]);
        $lot = ['menages' => [$m], 'habitats' => [$h]];

        $first = $this->syncPush($this->agentUser, $lot)->assertOk();
        $rec = Recensement::withoutGlobalScopes()->find($m['uuid']);
        $nom = $rec->nom_recensement;
        $updatedAt = $rec->updated_at->toIso8601String();

        $this->travel(5)->minutes();
        $second = $this->syncPush($this->agentUser, $lot)->assertOk();

        foreach ([$m['uuid'], $h['uuid']] as $uuid) {
            $a = $this->resultFor($first, $uuid);
            $b = $this->resultFor($second, $uuid);
            $this->assertSame([$a['status'], $a['reason'], $a['server_status'], $a['missing_fields']], [$b['status'], $b['reason'], $b['server_status'], $b['missing_fields']]);
            $this->assertSame($a['server_updated_at'], $b['server_updated_at']);
        }

        $rec->refresh();
        $this->assertSame(1, Recensement::withoutGlobalScopes()->count());
        $this->assertSame(2, MembreMenage::count());
        $this->assertSame(1, $rec->version);
        $this->assertSame($updatedAt, $rec->updated_at->toIso8601String());
        $this->assertSame($nom, $rec->nom_recensement);
        $this->assertSame(1, Maison::withoutGlobalScopes()->find($h['uuid'])->getMedia('photos_habitation')->count());
        $this->assertSame(1, Maison::withoutGlobalScopes()->find($h['uuid'])->version);
    }

    public function test_ordre_des_cles_different_reste_un_rejeu(): void
    {
        $m = $this->menagePayload();
        $this->syncPush($this->agentUser, ['menages' => [$m]])->assertOk();

        $this->syncPush($this->agentUser, ['menages' => [array_reverse($m, true) + ['status' => 'pending_sync']]])->assertOk();
        $this->assertSame(1, Recensement::withoutGlobalScopes()->find($m['uuid'])->version);
    }

    public function test_fiche_modifiee_avec_la_meme_photo_photo_non_dupliquee_nom_stable(): void
    {
        $h = $this->habitatPayload(['documents' => [['type' => 'facade', 'base64' => self::PNG]]]);
        $this->syncPush($this->agentUser, ['habitats' => [$h]])->assertOk();

        $this->syncPush($this->agentUser, ['habitats' => [array_merge($h, ['adresse' => 'TEST_Modifiee'])]])->assertOk();
        $maison = Maison::withoutGlobalScopes()->find($h['uuid']);
        $this->assertSame('TEST_Modifiee', $maison->adresse);
        $this->assertSame(2, $maison->version);
        $this->assertSame(1, $maison->getMedia('photos_habitation')->count());

        $m = $this->menagePayload();
        $this->syncPush($this->agentUser, ['menages' => [$m]])->assertOk();
        $nom = Recensement::withoutGlobalScopes()->find($m['uuid'])->nom_recensement;
        $this->syncPush($this->agentUser, ['menages' => [array_merge($m, ['adresse' => 'TEST_Autre'])]])->assertOk();
        $this->assertSame($nom, Recensement::withoutGlobalScopes()->find($m['uuid'])->nom_recensement);
    }

    public function test_rejeu_apres_validation_ne_remet_pas_la_fiche_en_soumis(): void
    {
        $m = $this->menagePayload();
        $this->syncPush($this->agentUser, ['menages' => [$m]])->assertOk();
        Recensement::withoutGlobalScopes()->find($m['uuid'])->forceFill(['statut' => RecensementStatut::VALIDE])->save();

        // Accusé de réception perdu : le mobile renvoie exactement la même version.
        $r = $this->resultFor($this->syncPush($this->agentUser, ['menages' => [$m]])->assertOk(), $m['uuid']);
        $this->assertContains($r['status'], ['accepted', 'incomplete']);
        $this->assertSame('valide', $r['server_status']);
        $this->assertNull($r['previous_status']);
        $this->assertSame(RecensementStatut::VALIDE, Recensement::withoutGlobalScopes()->find($m['uuid'])->statut);
        $this->assertSame(0, HistoriqueRecensement::count());
    }

    public function test_fiche_archivee_cote_serveur_conflit_explicite_sans_erreur(): void
    {
        $m = $this->menagePayload();
        $this->syncPush($this->agentUser, ['menages' => [$m]])->assertOk();
        Recensement::withoutGlobalScopes()->find($m['uuid'])->delete();

        $res = $this->syncPush($this->agentUser, ['menages' => [array_merge($m, ['adresse' => 'TEST_Apres_archivage'])]])->assertOk();
        $r = $this->resultFor($res, $m['uuid']);
        $this->assertSame(['conflict', 'uuid_collision'], [$r['status'], $r['reason']]);
        $this->assertStringContainsString('archivée', $r['message']);
        $this->assertTrue(Recensement::withoutGlobalScopes()->find($m['uuid'])->trashed());
    }

    public function test_uuid_d_une_fiche_d_un_autre_type_conflit(): void
    {
        $op = $this->operateurPayload();
        $this->syncPush($this->agentUser, ['operateurs' => [$op]])->assertOk();

        $m = $this->menagePayload(['uuid' => $op['uuid']]);
        $r = $this->resultFor($this->syncPush($this->agentUser, ['menages' => [$m]])->assertOk(), $op['uuid']);
        $this->assertSame(['conflict', 'uuid_collision'], [$r['status'], $r['reason']]);
        $this->assertNull(Recensement::withoutGlobalScopes()->find($op['uuid']));
    }
}
