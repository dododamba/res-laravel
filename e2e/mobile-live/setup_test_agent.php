<?php

// a11 V3 Lot 3A — données TEST_ du bout en bout mobile → Laravel (base jetable uniquement, via run_server.sh).
use App\Enums\AgentStatut;
use App\Models\Affectation;
use App\Models\Agent;
use App\Models\Parameters\BesoinPrioritaire;
use App\Models\Parameters\Carre;
use App\Models\Parameters\CategorieOperateur;
use App\Models\Parameters\Fonction;
use App\Models\Parameters\Quartier;
use App\Models\Parameters\Secteur;
use App\Models\Personne;
use App\Models\Role;
use App\Models\Taxe;
use App\Models\User;
use Illuminate\Support\Str;

$q = Quartier::create(['id' => (string) Str::uuid(), 'nom' => 'TEST_Q_E2E', 'code' => 'TEST-Q-E2E', 'slug' => 'test-q-e2e']);
$c = Carre::create(['id' => (string) Str::uuid(), 'nom' => 'TEST_C_E2E', 'code' => 'TEST-C-E2E', 'slug' => 'test-c-e2e', 'quartier_id' => $q->id]);
$s = Secteur::create(['nom' => 'TEST_S_E2E', 'code' => 'TEST-S-E2E', 'carre_id' => $c->id]);
$role = Role::where('slug', 'ROLE_ENQUETEUR')->firstOrFail();
$u = User::create(['id' => (string) Str::uuid(), 'email' => 'test_agent_e2e@test.local', 'password' => bcrypt('TEST_Initial_2026'), 'firstname' => 'TEST_Agent', 'lastname' => 'TEST_E2E', 'is_verified' => true, 'is_active' => true, 'status' => 'active']);
$u->forceFill(['must_change_password' => true])->save();
$u->roles()->attach($role->id);
$p = Personne::create(['id' => (string) Str::uuid(), 'prenom' => 'TEST_P', 'nom' => 'TEST_E2E', 'email' => 'test_agent_e2e_p@test.local']);
$f = Fonction::where('code', 'ENQUETEUR')->firstOrFail();
$a = Agent::create(['id' => (string) Str::uuid(), 'personne_id' => $p->id, 'user_id' => $u->id, 'fonction_id' => $f->id, 'matricule' => 'TEST_E2E', 'statut' => AgentStatut::ACTIF]);
$aff = Affectation::create(['agent_id' => $a->id, 'fonction_id' => $f->id, 'quartier_id' => $q->id, 'carre_id' => $c->id, 'statut' => Affectation::STATUT_ACTIF, 'date_debut' => now()->subDay()]);
echo json_encode(['quartier' => $q->id, 'carre' => $c->id, 'secteur' => $s->id, 'user' => $u->id, 'affectation' => $aff->id,
    'counts' => ['cat_op' => CategorieOperateur::count(), 'taxes' => Taxe::count(), 'besoins' => BesoinPrioritaire::count()]]),"\n";
