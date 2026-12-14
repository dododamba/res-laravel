<?php

namespace Tests\Feature\Backend;

use App\Models\Affectation;
use App\Models\Agent;
use App\Models\Parameters\Fonction;
use App\Models\Parameters\Quartier;
use App\Models\Personne;
use App\Models\Recensement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Security\Concerns\CreatesSecurityActors;
use Tests\TestCase;

/**
 * BE-010 : le cache « dashboard.stats » était global alors que ses requêtes sont filtrées
 * par le périmètre du premier visiteur.
 */
class DashboardStatsCacheScopeTest extends TestCase
{
    use CreatesSecurityActors;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // UserRecordFilterScope est désactivé en console (BE-017, hors lot) : on simule une requête
        // web réelle pour que le filtre de périmètre s'applique comme en production.
        $property = new \ReflectionProperty($this->app, 'isRunningInConsole');
        $property->setValue($this->app, false);
    }

    private function agentAffecte(Quartier $quartier): User
    {
        $user = $this->makeUser('ROLE_ENQUETEUR');
        $fonction = Fonction::create(['id' => (string) Str::uuid(), 'nom' => 'TEST_Enq', 'code' => 'TEST-E'.Str::random(4), 'slug' => 'test-enq-'.Str::random(6)]);
        $personne = Personne::create(['id' => (string) Str::uuid(), 'nom' => 'TEST_P', 'prenom' => 'TEST', 'genre' => 'M', 'email' => 'test_'.Str::random(8).'@test.local']);
        $agent = Agent::create([
            'id' => (string) Str::uuid(), 'personne_id' => $personne->id, 'fonction_id' => $fonction->id,
            'matricule' => 'TEST-'.Str::random(6), 'statut' => 'actif', 'user_id' => $user->id,
        ]);
        Affectation::create([
            'agent_id' => $agent->id, 'fonction_id' => $fonction->id, 'quartier_id' => $quartier->id,
            'date_debut' => now()->subDay(), 'statut' => Affectation::STATUT_ACTIF,
        ]);

        return $user;
    }

    public function test_les_statistiques_en_cache_ne_fuient_pas_entre_perimetres(): void
    {
        $qa = Quartier::create(['id' => (string) Str::uuid(), 'nom' => 'TEST_QA', 'code' => 'TEST-QA']);
        $qb = Quartier::create(['id' => (string) Str::uuid(), 'nom' => 'TEST_QB', 'code' => 'TEST-QB']);
        foreach ([$qa, $qa, $qb] as $q) {
            Recensement::create(['id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'quartier_id' => $q->id, 'chef_nom' => 'TEST_Chef']);
        }

        $agentA = $this->agentAffecte($qa);
        $agentB = $this->agentAffecte($qb);
        $admin = $this->makeUser('ROLE_ADMIN');

        // L'agent A visite en premier : avant correctif, son calcul était servi à tous.
        $this->actingAs($agentA)->get('/')->assertOk()->assertViewHas('stats', fn ($s) => (int) $s['total_menages'] === 2);
        $this->resetAuth();
        $this->actingAs($agentB)->get('/')->assertOk()->assertViewHas('stats', fn ($s) => (int) $s['total_menages'] === 1);
        $this->resetAuth();
        $this->actingAs($admin)->get('/')->assertOk()->assertViewHas('stats', fn ($s) => (int) $s['total_menages'] === 3);
    }
}
