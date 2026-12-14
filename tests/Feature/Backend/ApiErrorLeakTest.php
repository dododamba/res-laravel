<?php

namespace Tests\Feature\Backend;

use App\Enums\TaxeStatut;
use App\Exceptions\DuplicateRecordException;
use App\Exceptions\PublicErrorMessage;
use App\Models\Operateur;
use App\Models\Parameters\Carre;
use App\Models\Parameters\Quartier;
use App\Models\Taxe;
use App\Models\TaxeOperateur;
use App\Services\PaymentProcessingService;
use App\Services\TaxPaymentService;
use Exception;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\Security\Concerns\CreatesSecurityActors;
use Tests\TestCase;

/**
 * BE-007 / BE-024 : plus de message d'exception interne dans les réponses de l'API,
 * plus de catch(Exception) qui avale validation/autorisation, doublons → 409.
 */
class ApiErrorLeakTest extends TestCase
{
    use CreatesSecurityActors;
    use RefreshDatabase;

    private const SECRET = 'SQLSTATE[42S22]: Column not found: secret_column in /var/www/app';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.debug' => false]);
    }

    private function assertNoLeak($response): void
    {
        $body = $response->getContent();
        $this->assertStringNotContainsString('SQLSTATE', $body);
        $this->assertStringNotContainsString('secret_column', $body);
        $this->assertStringNotContainsString('"exception"', $body);
    }

    private function taxeOperateur(): TaxeOperateur
    {
        $op = Operateur::create(['id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'nom_commercial' => 'TEST_Op']);
        $taxe = Taxe::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'code' => 'TEST-T1', 'nom' => 'TEST_Taxe',
            'montant' => 1000, 'mode_calcul' => 'fixe', 'periodicite' => 'annuelle', 'actif' => true,
        ]);

        return TaxeOperateur::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'operateur_id' => $op->id, 'taxe_id' => $taxe->id,
            'annee_fiscale' => 2026, 'montant_attendu' => 1000, 'montant_paye' => 0, 'reste_a_payer' => 1000,
            'date_limite' => now()->addMonth(), 'statut' => TaxeStatut::A_PAYER,
        ]);
    }

    public function test_exoneration_creee_repond_201_sans_erreurs(): void
    {
        $admin = $this->makeUser('ROLE_ADMIN');
        $taxeOp = $this->taxeOperateur();

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/exonerations', [
            'taxe_operateur_id' => $taxeOp->id, 'motif' => 'TEST_motif', 'autorite' => 'TEST_Maire', 'montant_exonere' => 500,
        ])->assertStatus(201)->assertJsonPath('success', true)->assertJsonPath('errors', []);
    }

    public function test_taxe_introuvable_et_validation_au_format_du_contrat(): void
    {
        $admin = $this->makeUser('ROLE_ADMIN');

        $r = $this->actingAs($admin, 'sanctum')->getJson('/api/v1/taxes/'.Str::uuid());
        $r->assertStatus(404)->assertJsonPath('code', 'not_found');
        $this->assertNoLeak($r);

        $r = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/taxes', ['nom' => 'TEST_sans_code']);
        $r->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors(['code', 'montant']);
        $this->assertNoLeak($r);
    }

    public function test_erreur_technique_paiement_legacy_renvoie_500_generique(): void
    {
        $admin = $this->makeUser('ROLE_ADMIN');
        $taxeOp = $this->taxeOperateur();
        $this->mock(PaymentProcessingService::class, fn ($m) => $m->shouldReceive('recordPayment')->andThrow(new RuntimeException(self::SECRET)));

        $r = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/paiements', [
            'taxe_operateur_id' => $taxeOp->id, 'montant' => 100, 'mode_paiement' => 'Espèces',
        ]);
        $r->assertStatus(500)->assertJsonPath('code', 'server_error')->assertJsonPath('message', 'Erreur interne du serveur.');
        $this->assertNoLeak($r);
    }

    public function test_erreur_technique_encaissement_mobile_ne_fuit_pas(): void
    {
        $user = $this->makeUser('ROLE_ADMIN');
        $this->partialMock(TaxPaymentService::class, fn ($m) => $m->shouldReceive('recordMobilePayment')->andThrow(new RuntimeException(self::SECRET)));

        $r = $this->actingAs($user, 'sanctum')->postJson('/api/v1/tax-payments', [
            'uuid' => (string) Str::uuid(), 'taxe_operateur_id' => (string) Str::uuid(), 'montant' => 100, 'mode_paiement' => 'Espèces',
        ]);
        $r->assertStatus(500)->assertJsonPath('code', 'server_error');
        $this->assertNoLeak($r);

        $r = $this->actingAs($user, 'sanctum')->postJson('/api/v1/tax-payments/sync', ['payments' => [[
            'uuid' => (string) Str::uuid(), 'taxe_operateur_id' => (string) Str::uuid(), 'montant' => 100, 'mode_paiement' => 'Espèces',
        ]]]);
        $r->assertOk()->assertJsonCount(1, 'data.errors');
        $this->assertNoLeak($r);
    }

    public function test_validation_encaissement_mobile_passe_par_l_enveloppe_unique(): void
    {
        $user = $this->makeUser('ROLE_ADMIN');

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/tax-payments', ['montant' => 0])
            ->assertStatus(422)->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors(['montant', 'mode_paiement']);
    }

    public function test_doublon_habitat_et_rejeu_uuid_renvoient_409(): void
    {
        $admin = $this->makeUser('ROLE_ADMIN');
        $q = Quartier::create(['id' => (string) Str::uuid(), 'nom' => 'TEST_Q', 'code' => 'TEST-Q']);
        $carre = Carre::create(['id' => (string) Str::uuid(), 'quartier_id' => $q->id, 'nom' => 'TEST_C', 'code' => 'TEST-C', 'slug' => 'test-c']);
        $uuid = (string) Str::uuid();
        $payload = ['uuid' => $uuid, 'numeroPorte' => '7', 'adresse' => 'TEST_Rue 7', 'carreId' => $carre->id];

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/maisons', $payload)->assertStatus(201);

        // Même habitation (adresse + porte + carré) sous un autre uuid : doublon métier.
        $r = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/maisons', array_merge($payload, ['uuid' => (string) Str::uuid()]));
        $r->assertStatus(409)->assertJsonPath('code', 'conflict')
            ->assertJsonPath('message', 'Une habitation avec la même adresse, le même numéro de porte et dans le même carré existe déjà.');
        $this->assertNoLeak($r);

        // Rejeu du même uuid avec un autre contenu : violation de clé primaire → 409, sans SQL.
        $r = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/maisons', array_merge($payload, ['adresse' => 'TEST_Autre rue']));
        $r->assertStatus(409)->assertJsonPath('code', 'conflict');
        $this->assertNoLeak($r);
    }

    public function test_doublon_operateur_rccm_renvoie_409(): void
    {
        $admin = $this->makeUser('ROLE_ADMIN');
        Operateur::create(['id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'nom_commercial' => 'TEST_Existant', 'rccm' => 'TEST-RCCM-1']);

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/operateurs', ['nomCommercial' => 'TEST_Nouveau', 'rccm' => 'TEST-RCCM-1'])
            ->assertStatus(409)->assertJsonPath('code', 'conflict')
            ->assertJsonPath('message', 'Ce numéro RCCM est déjà enregistré pour un autre opérateur économique.');
    }

    public function test_statistiques_hors_perimetre_403_sans_message_interne(): void
    {
        $agent = $this->makeUser('ROLE_ENQUETEUR');
        $q = Quartier::create(['id' => (string) Str::uuid(), 'nom' => 'TEST_Q', 'code' => 'TEST-Q']);

        $r = $this->actingAs($agent, 'sanctum')->getJson('/api/v1/statistics/quartiers?quartier_id='.$q->id);
        $r->assertStatus(403)->assertJsonPath('code', 'forbidden')
            ->assertJsonPath('message', 'Accès refusé : ce quartier ne fait pas partie de votre périmètre autorisé.');
        $this->assertStringNotContainsString((string) $q->id, $r->json('message'));
    }

    public function test_message_public_des_erreurs_de_synchronisation(): void
    {
        $this->assertSame('Doublon', PublicErrorMessage::from(new DuplicateRecordException('Doublon')));
        $this->assertSame('Règle métier', PublicErrorMessage::from(new Exception('Règle métier')));
        $sql = new QueryException('sqlite', 'select secret_column', [], new Exception(self::SECRET));
        $this->assertSame('Générique', PublicErrorMessage::from($sql, 'Générique'));
        $this->assertSame('Générique', PublicErrorMessage::from(new RuntimeException(self::SECRET), 'Générique'));
    }
}
