<?php

namespace Tests\Feature\Security\Concerns;

use App\Enums\AgentStatut;
use App\Models\Affectation;
use App\Models\Agent;
use App\Models\Parameters\Carre;
use App\Models\Parameters\Fonction;
use App\Models\Parameters\Quartier;
use App\Models\Personne;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Agents terrain TEST_ avec affectations (périmètres distincts) pour les tests a03 V3.
 */
trait CreatesFieldAgents
{
    use CreatesSecurityActors;

    protected function quartier(string $label): Quartier
    {
        $slug = 'test-q-'.Str::lower(Str::random(6));

        return Quartier::create(['id' => (string) Str::uuid(), 'nom' => 'TEST_'.$label, 'code' => strtoupper($slug), 'slug' => $slug]);
    }

    protected function carre(Quartier $quartier, string $label): Carre
    {
        $slug = 'test-c-'.Str::lower(Str::random(6));

        return Carre::create(['id' => (string) Str::uuid(), 'nom' => 'TEST_'.$label, 'code' => strtoupper($slug), 'slug' => $slug, 'quartier_id' => $quartier->id]);
    }

    /**
     * Agent + compte utilisateur du rôle donné ; affectations actives : [['quartier' => Q, 'carre' => C|null], ...].
     *
     * @return array{0: User, 1: Agent}
     */
    protected function fieldAgent(string $roleSlug, array $affectations = []): array
    {
        $user = $this->makeUser($roleSlug);
        $suffix = Str::lower(Str::random(6));
        $personne = Personne::create(['id' => (string) Str::uuid(), 'prenom' => 'TEST_P', 'nom' => 'TEST_'.$suffix, 'email' => "test_agent_{$suffix}@test.local"]);
        $fonction = Fonction::create(['id' => (string) Str::uuid(), 'nom' => 'TEST_F_'.$suffix, 'code' => 'TEST_F_'.$suffix, 'slug' => 'test-f-'.$suffix]);
        $agent = Agent::create([
            'id' => (string) Str::uuid(), 'personne_id' => $personne->id, 'user_id' => $user->id, 'fonction_id' => $fonction->id,
            'matricule' => 'TEST_'.$suffix, 'statut' => AgentStatut::ACTIF,
        ]);

        foreach ($affectations as $aff) {
            Affectation::create([
                'agent_id' => $agent->id,
                'fonction_id' => $fonction->id,
                'quartier_id' => ($aff['quartier'] ?? null)?->id,
                'carre_id' => ($aff['carre'] ?? null)?->id,
                'statut' => Affectation::STATUT_ACTIF,
                'date_debut' => now()->subDay(),
                'date_fin' => $aff['date_fin'] ?? null,
            ]);
        }

        return [$user->fresh(), $agent];
    }
}
