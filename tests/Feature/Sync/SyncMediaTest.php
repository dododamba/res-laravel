<?php

namespace Tests\Feature\Sync;

use App\Models\Maison;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\Feature\Sync\Concerns\SyncFixtures;
use Tests\TestCase;

/**
 * BE-035 — pièces jointes base64 de /sync : plus d'erreur avalée (fiche refusée avec le motif par
 * document), type réel contrôlé, aucun fichier orphelin si la fiche est annulée.
 */
class SyncMediaTest extends TestCase
{
    use RefreshDatabase, SyncFixtures;

    private const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->setUpSyncFixtures();
    }

    private function pdf(): string
    {
        return 'data:application/pdf;base64,'.base64_encode("%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n");
    }

    public function test_photo_et_titre_foncier_valides_attaches(): void
    {
        $h = $this->habitatPayload(['documents' => [
            ['type' => 'facade', 'label' => 'Façade', 'base64' => self::PNG],
            ['type' => 'foncier', 'label' => 'Titre', 'base64' => $this->pdf()],
            ['type' => 'interieur', 'label' => 'Intérieur', 'added' => false], // emplacement vide
        ]]);

        $r = $this->resultFor($this->syncPush($this->agentUser, ['habitats' => [$h]])->assertOk(), $h['uuid']);
        $this->assertContains($r['status'], ['accepted', 'incomplete']);
        $maison = Maison::withoutGlobalScopes()->find($h['uuid']);
        $this->assertSame(1, $maison->getMedia('photos_habitation')->count());
        $this->assertSame(1, $maison->getMedia('documents_cadastre')->count());
    }

    public function test_document_illisible_ou_type_refuse_fiche_rejetee_avec_motif(): void
    {
        $illisible = $this->habitatPayload(['documents' => [['type' => 'facade', 'base64' => 'data:image/jpeg;base64,@@pas du base64@@']]]);
        $svg = $this->habitatPayload(['documents' => [['type' => 'facade', 'base64' => 'data:image/svg+xml;base64,'.base64_encode('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')]]]);
        $pdfEnPhoto = $this->habitatPayload(['documents' => [['type' => 'facade', 'base64' => self::PNG], ['type' => 'facade', 'base64' => $this->pdf()]]]);

        $res = $this->syncPush($this->agentUser, ['habitats' => [$illisible, $svg, $pdfEnPhoto]])->assertOk();

        $r = $this->resultFor($res, $illisible['uuid']);
        $this->assertSame(['rejected', 'validation'], [$r['status'], $r['reason']]);
        $this->assertStringContainsString('illisible', $r['errors']['documents.0'][0]);

        $r = $this->resultFor($res, $svg['uuid']);
        $this->assertSame(['rejected', 'validation'], [$r['status'], $r['reason']]);
        $this->assertArrayHasKey('documents.0', $r['errors']);

        $r = $this->resultFor($res, $pdfEnPhoto['uuid']);
        $this->assertSame(['rejected', 'validation'], [$r['status'], $r['reason']]);
        $this->assertArrayHasKey('documents.1', $r['errors']);

        $this->assertSame(0, Maison::withoutGlobalScopes()->count());
        $this->assertSame(0, Media::count());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_panne_apres_ecriture_d_un_fichier_aucun_orphelin(): void
    {
        $n = 0;
        Media::created(function () use (&$n) {
            if (++$n === 2) {
                throw new \RuntimeException('TEST panne disque /var/secret');
            }
        });
        $h = $this->habitatPayload(['documents' => [
            ['type' => 'facade', 'base64' => self::PNG],
            ['type' => 'foncier', 'base64' => $this->pdf()],
        ]]);

        $r = $this->resultFor($this->syncPush($this->agentUser, ['habitats' => [$h]])->assertOk(), $h['uuid']);
        $this->assertSame(['rejected', 'server_error'], [$r['status'], $r['reason']]);
        $this->assertStringNotContainsString('secret', $r['message']);
        $this->assertNull(Maison::withoutGlobalScopes()->find($h['uuid']));
        $this->assertSame(0, Media::count());
        $this->assertSame([], Storage::disk('public')->allFiles(), 'fichiers orphelins sur le disque');
    }
}
