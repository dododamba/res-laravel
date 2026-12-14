<?php

namespace Tests\Feature\Backend\Concerns;

use App\Enums\TaxeStatut;
use App\Models\AuditLog;
use App\Models\HistoriquePaiement;
use App\Models\Operateur;
use App\Models\PaiementTaxe;
use App\Models\Parameters\Quartier;
use App\Models\Taxe;
use App\Models\TaxeOperateur;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Security\Concerns\CreatesFieldAgents;

/**
 * Jeu de données TEST_ commun aux tests a01 des paiements mobiles (SEC-029, BE-041, BE-042) :
 * taxes, opérateurs, créances, appels /tax-payments et /tax-payments/sync, photographie des écritures.
 */
trait BuildsTaxPaymentFixtures
{
    use CreatesFieldAgents;

    protected function taxe(string $code, string $nom, int $montant, int $ordre): Taxe
    {
        return Taxe::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'code' => $code, 'nom' => $nom,
            'montant' => $montant, 'mode_calcul' => 'fixe', 'periodicite' => 'annuelle', 'actif' => true, 'ordre' => $ordre,
        ]);
    }

    protected function operateur(string $nom, Quartier $quartier): Operateur
    {
        // `uuid` différent de `id` : les deux formes d'`operateur_id` sont réellement distinctes.
        return Operateur::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'nom_commercial' => $nom,
            'quartier_id' => $quartier->id, 'effectif_total' => 1, 'statut' => 'valide',
        ]);
    }

    protected function creance(Operateur $op, Taxe $taxe, int $annee, int $montant): TaxeOperateur
    {
        $id = (string) Str::uuid();

        return TaxeOperateur::create([
            'id' => $id, 'uuid' => $id, 'operateur_id' => $op->id, 'taxe_id' => $taxe->id, 'annee_fiscale' => $annee,
            'montant_attendu' => $montant, 'montant_paye' => 0, 'reste_a_payer' => $montant,
            'date_limite' => Carbon::create($annee, 12, 31), 'statut' => TaxeStatut::A_PAYER,
        ]);
    }

    protected function paiement(array $champs): array
    {
        return array_merge(['uuid' => (string) Str::uuid(), 'montant' => 1000, 'mode_paiement' => 'Espèces'], $champs);
    }

    protected function payer(array $body, User $user): TestResponse
    {
        $this->resetAuth();

        return $this->actingAs($user, 'sanctum')->postJson('/api/v1/tax-payments', $body);
    }

    protected function syncPaiements(array $payments, User $user): TestResponse
    {
        $this->resetAuth();

        return $this->actingAs($user, 'sanctum')->postJson('/api/v1/tax-payments/sync', ['payments' => $payments]);
    }

    /** État complet des tables touchées par un encaissement (créances supprimées comprises). */
    protected function etat(): array
    {
        return [
            'paiements' => PaiementTaxe::withTrashed()->count(),
            'historique' => HistoriquePaiement::count(),
            'audit_encaissement' => AuditLog::where('action', 'ENCAISSEMENT_TAXE_MOBILE')->count(),
            'creances' => TaxeOperateur::withTrashed()->orderBy('id')->get()
                ->map(fn (TaxeOperateur $c) => implode('|', [
                    $c->id, (float) $c->montant_paye, (float) $c->reste_a_payer, $c->statut->value,
                    $c->trashed() ? 'supprimee' : 'active',
                ]))->all(),
        ];
    }

    protected function assert403(TestResponse $res, string $contexte = ''): void
    {
        $this->assertSame(403, $res->status(), $contexte.' → '.$res->getContent());
        $res->assertJsonPath('success', false)->assertJsonPath('code', 'forbidden');
    }

    protected function assert422(TestResponse $res, string $champ, string $contexte = ''): void
    {
        $this->assertSame(422, $res->status(), $contexte.' → '.$res->getContent());
        $res->assertJsonPath('success', false)
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonStructure(['errors' => [$champ]]);
    }
}
