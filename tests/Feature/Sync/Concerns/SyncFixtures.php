<?php

namespace Tests\Feature\Sync\Concerns;

use App\Models\Parameters\Carre;
use App\Models\Parameters\Quartier;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Security\Concerns\CreatesFieldAgents;

/**
 * Jeu de données TEST_ pour les tests du push /sync (a05, V3 Lot 1-2) : un quartier Q, un carré C,
 * un enquêteur affecté au carré C. Les appels passent par HTTP (le scope global est actif hors console).
 */
trait SyncFixtures
{
    use CreatesFieldAgents;

    protected Quartier $q;

    protected Carre $c;

    protected User $agentUser;

    protected function setUpSyncFixtures(): void
    {
        $this->q = $this->quartier('SYNC_Q');
        $this->c = $this->carre($this->q, 'SYNC_C');
        [$this->agentUser] = $this->fieldAgent('ROLE_ENQUETEUR', [['quartier' => $this->q, 'carre' => $this->c]]);
    }

    protected function syncPush(User $user, array $body): TestResponse
    {
        $this->resetAuth();

        return $this->actingAs($user, 'sanctum')->postJson('/api/v1/sync', $body);
    }

    /** Résultat de la fiche `$uuid` dans data.results. */
    protected function resultFor(TestResponse $res, ?string $uuid): array
    {
        foreach ($res->json('data.results') ?? [] as $r) {
            if ($r['uuid'] === $uuid) {
                return $r;
            }
        }
        $this->fail("Aucun résultat pour la fiche $uuid : ".json_encode($res->json()));
    }

    protected function menagePayload(array $extra = []): array
    {
        return array_merge([
            'uuid' => (string) Str::uuid(),
            'quartierId' => $this->q->id,
            'carreId' => $this->c->id,
            'adresse' => 'TEST_Rue '.Str::random(6),
            'telephonePrincipal' => '06'.random_int(10000000, 99999999),
            'members' => [
                ['uuid' => (string) Str::uuid(), 'nom' => 'TEST_Chef', 'prenom' => 'TEST_P', 'sexe' => 'M', 'age' => 40, 'lien' => 'Chef', 'profession' => 'TEST_Prof', 'niveauScolaire' => 'Primaire'],
            ],
        ], $extra);
    }

    protected function habitatPayload(array $extra = []): array
    {
        return array_merge([
            'uuid' => (string) Str::uuid(),
            'quartierId' => $this->q->id,
            'carreId' => $this->c->id,
            'numeroPorte' => 'TEST_'.Str::random(4),
            'adresse' => 'TEST_Rue H '.Str::random(6),
        ], $extra);
    }

    protected function operateurPayload(array $extra = []): array
    {
        return array_merge([
            'uuid' => (string) Str::uuid(),
            'quartierId' => $this->q->id,
            'carreId' => $this->c->id,
            'nomCommercial' => 'TEST_Op '.Str::random(6),
            'promoteur' => 'TEST_Prenom TEST_Nom',
            'telephone' => '06'.random_int(10000000, 99999999),
            'adresse' => 'TEST_Rue O '.Str::random(6),
        ], $extra);
    }
}
