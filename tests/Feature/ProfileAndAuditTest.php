<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Role;
use App\Models\AuditLog;
use App\Models\Parameters\Fonction;
use App\Models\Personne;
use App\Models\Agent;
use App\Enums\AgentStatut;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProfileAndAuditTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $enqueteurUser;
    private Agent $enqueteurAgent;
    private Role $adminRole;
    private Role $enqueteurRole;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);

        // 1. Create system roles
        $this->adminRole = Role::create([
            'id' => (string) Str::uuid(),
            'name' => 'Super Administrateur',
            'slug' => 'ROLE_SUPER_ADMIN',
            'description' => 'Full access'
        ]);

        $this->enqueteurRole = Role::create([
            'id' => (string) Str::uuid(),
            'name' => 'Enquêteur',
            'slug' => 'ROLE_ENQUETEUR',
            'description' => 'Collector'
        ]);

        // 2. Create admin user with AUDIT_VIEW permission attached to their role
        $this->admin = User::create([
            'id' => (string) Str::uuid(),
            'email' => 'admin@recensement.gov',
            'password' => bcrypt('password123'),
            'firstname' => 'Admin',
            'lastname' => 'User',
            'is_verified' => true,
            'is_active' => true,
        ]);
        $this->admin->roles()->attach($this->adminRole->id);

        $this->adminRole->permissions()->create([
            'id' => (string) Str::uuid(),
            'name' => 'AUDIT_VIEW',
            'category' => 'Sécurité'
        ]);

        // 3. Create regular user and field Agent
        $this->enqueteurUser = User::create([
            'id' => (string) Str::uuid(),
            'email' => 'enqueteur@recensement.gov',
            'password' => bcrypt('password123'),
            'firstname' => 'Émile',
            'lastname' => 'Zola',
            'is_verified' => true,
            'is_active' => true,
        ]);
        $this->enqueteurUser->roles()->attach($this->enqueteurRole->id);

        $fonctionAgent = Fonction::create([
            'id' => (string) Str::uuid(),
            'nom' => 'Enquêteur Terrain',
            'code' => 'ENQ',
            'slug' => 'enqueteur-terrain',
        ]);

        $personne = Personne::create([
            'id' => (string) Str::uuid(),
            'nom' => 'Zola',
            'prenom' => 'Émile',
            'telephone' => '0612345678',
            'email' => 'enqueteur@recensement.gov'
        ]);

        $this->enqueteurAgent = Agent::create([
            'id' => (string) Str::uuid(),
            'personne_id' => $personne->id,
            'fonction_id' => $fonctionAgent->id,
            'user_id' => $this->enqueteurUser->id,
            'matricule' => 'AGT-2026-0001',
            'sexe' => 'M',
            'statut' => AgentStatut::ACTIF,
        ]);

        $this->admin->refresh();
        $this->enqueteurUser->refresh();
    }

    /**
     * Test: Logged-in user can access their Agent profile.
     */
    public function test_page_mon_profil_charge_avec_succes(): void
    {
        $response = $this->actingAs($this->enqueteurUser)
                         ->get(route('profile.show'));

        $response->assertStatus(200);
        $response->assertViewIs('profile.show');
        $response->assertViewHas('user');
    }

    /**
     * Test: Logged-in user can access their Account settings.
     */
    public function test_page_parametres_compte_charge_avec_succes(): void
    {
        $response = $this->actingAs($this->enqueteurUser)
                         ->get(route('profile.edit'));

        $response->assertStatus(200);
        $response->assertViewIs('user.edit');
        $response->assertViewHas('user');
        $response->assertViewHas('isSelfEdit', true);
    }

    /**
     * Test: User can update their contact and upload an avatar successfully.
     */
    public function test_mise_a_jour_parametres_compte_avec_avatar(): void
    {
        $payload = [
            'firstname' => 'Émile Nouveau',
            'lastname' => 'Zola Nouveau',
            'email' => 'emile.nouveau@recensement.gov',
            'telephone' => '0699887766',
        ];

        $response = $this->actingAs($this->enqueteurUser)
                         ->put(route('profile.update'), $payload);

        $response->assertRedirect(route('profile.show'));
        $response->assertSessionHas('success');

        // Check SQLite User table update
        $this->assertDatabaseHas('users', [
            'id' => $this->enqueteurUser->id,
            'firstname' => 'Émile Nouveau',
            'email' => 'emile.nouveau@recensement.gov',
        ]);

        // Check physical Personne table synchronization (Symfony rule)
        $this->assertDatabaseHas('personnes', [
            'id' => $this->enqueteurAgent->personne_id,
            'prenom' => 'Émile Nouveau',
            'email' => 'emile.nouveau@recensement.gov',
        ]);
    }

    /**
     * Test: Admin with AUDIT_VIEW can view security audit logs.
     */
    public function test_page_audit_log_charge_avec_succes_pour_admin(): void
    {
        // Setup an audit log record
        AuditLog::create([
            'id' => (string) Str::uuid(),
            'user_identifier' => 'admin@recensement.gov',
            'action' => 'CONNEXION',
            'ip_address' => '127.0.0.1',
            'result' => 'success',
        ]);

        $response = $this->actingAs($this->admin)
                         ->get(route('audit.index'));

        $response->assertStatus(200);
        $response->assertViewIs('audit.index');
        $response->assertViewHas('logs');
    }

    /**
     * Test: Regular user is blocked from viewing audit logs (403).
     */
    public function test_page_audit_log_bloque_les_non_admins(): void
    {
        $response = $this->actingAs($this->enqueteurUser)
                         ->get(route('audit.index'));

        $response->assertStatus(403);
    }

    /**
     * Test: Ionic App Login Compatibility endpoint (/api/v1/auth/login) with 'username'.
     */
    public function test_connexion_api_compatibilite_ionic_avec_username(): void
    {
        $payload = [
            'username' => 'enqueteur@recensement.gov',
            'password' => 'password123',
        ];

        $response = $this->postJson('/api/v1/auth/login', $payload);

        $response->assertStatus(200);
        $response->assertJsonPath('status', 'success');
        $response->assertJsonStructure([
            'status',
            'message',
            'data' => [
                'token',
                'token_type',
                'user' => [
                    'id',
                    'email',
                    'fullname',
                    'role',
                    'agent_matricule',
                    'agent_id',
                ]
            ]
        ]);
    }

    /**
     * Test: Ionic App Profile Compatibility endpoint (/api/v1/auth/profile).
     */
    public function test_profil_api_compatibilite_ionic(): void
    {
        // Obtain a valid token first
        $token = $this->enqueteurUser->createToken('test-token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
                         ->getJson('/api/v1/auth/profile');

        $response->assertStatus(200);
        $response->assertJsonPath('status', 'success');
        $response->assertJsonPath('data.email', 'enqueteur@recensement.gov');
        $response->assertJsonPath('data.agent_matricule', 'AGT-2026-0001');
    }

    /**
     * Test: Dynamic Mobile Dashboard endpoint (/api/v1/dashboard) returns correct keys.
     */
    public function test_api_dashboard_mobile_dynamique(): void
    {
        $token = $this->enqueteurUser->createToken('test-token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
                         ->getJson('/api/v1/dashboard');

        $response->assertStatus(200);
        $response->assertJsonPath('status', 'success');
        $response->assertJsonStructure([
            'status',
            'message',
            'data' => [
                'stats' => [
                    'menages',
                    'habitats',
                    'fiscal',
                ],
                'recentActivity'
            ]
        ]);
    }

    /**
     * Test: Mobile assignments list (/api/v1/assignments) maps correct keys.
     */
    public function test_api_assignments_mobile(): void
    {
        $token = $this->enqueteurUser->createToken('test-token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
                         ->getJson('/api/v1/assignments');

        $response->assertStatus(200);
        $response->assertJsonPath('status', 'success');
        $response->assertJsonStructure([
            'status',
            'message',
            'data' => [
                '*' => [
                    'id',
                    'campaign' => [
                        'id',
                        'nom',
                        'statut',
                        'dateDebut',
                        'dateFin',
                        'annee',
                    ],
                    'secteurs',
                    'responsable',
                    'dateDebut',
                    'dateFin',
                    'statut',
                    'fichesAttribuees',
                    'fichesRealisees',
                ]
            ]
        ]);
    }

    /**
     * Test: Mobile global stats returns correct keys (QA-002).
     * Route utilisée par le mobile : /api/v1/statistics/global (même méthode de contrôleur que la
     * route legacy /api/v1/global-stats, désormais réservée aux administrateurs : 403 pour l'enquêteur).
     */
    public function test_api_global_stats_mobile(): void
    {
        $token = $this->enqueteurUser->createToken('test-token')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/global-stats')
            ->assertStatus(403)
            ->assertJsonPath('code', 'forbidden');

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
                         ->getJson('/api/v1/statistics/global');

        $response->assertStatus(200);
        $response->assertJsonPath('status', 'success');
        $response->assertJsonStructure([
            'status',
            'message',
            'data' => [
                'total_menages',
                'total_population',
                'total_hommes',
                'total_femmes',
                'total_enfants',
                'total_jeunes',
                'total_handicapes',
                'instruction_aucun',
                'instruction_primaire',
                'instruction_secondaire',
                'instruction_superieur',
                'total_habitations',
                'total_entreprises',
                'homme_ratio',
                'femme_ratio',
            ]
        ]);
    }

    /**
     * Test: API Synchronization compatibility with original Ionic mobile payload structures.
     *
     * QA-005 (a11, V3 Lot 1-2) — l'intention (l'ancien format mobile « chef* » en camelCase reste lisible)
     * est conservée ; les attentes suivent les règles décidées :
     *  - quartier + carré dans le payload et enquêteur affecté au carré : DEC-041 / SEC-004 (sans eux,
     *    la fiche est rejected) ;
     *  - réponse §3.6 : 200 + data.results[] (status par fiche) ;
     *  - ancien « observations = Situation Matrimoniale…\nProfession… » (texte concaténé) → NULL :
     *    situation matrimoniale et profession sont stockées sur le membre « Chef » (DEC-014, BE-001) ;
     *  - ancien nombre_hommes 2 / femmes 3 / personnes 5 (compteurs déclarés) → compteurs calculés depuis
     *    les membres réellement transmis (DEC-042) : ici le chef seul → personnes 1, hommes 1, femmes 0 ;
     *  - instruction « Supérieur » du chef → instruction_superieur 1 (inchangé ; identique en portée
     *    « chef » ou « tous » DEC-045, le ménage n'ayant qu'un membre) ;
     *  - adresse absente → fiche acceptée, adresse NULL (DEC-085), jamais une adresse inventée.
     */
    public function test_api_synchronisation_compatibilite_ionic_payload(): void
    {
        // 1. Create dependencies
        $besoin = \App\Models\Parameters\BesoinPrioritaire::create([
            'id' => (string) Str::uuid(),
            'nom' => 'Eau Potable',
            'code' => 'EAU',
            'slug' => 'eau-potable',
        ]);
        $quartier = \App\Models\Parameters\Quartier::create(['id' => (string) Str::uuid(), 'nom' => 'TEST_Q_Ionic', 'code' => 'TEST-QI', 'slug' => 'test-q-ionic']);
        $carre = \App\Models\Parameters\Carre::create(['id' => (string) Str::uuid(), 'nom' => 'TEST_C_Ionic', 'code' => 'TEST-CI', 'slug' => 'test-c-ionic', 'quartier_id' => $quartier->id]);
        \App\Models\Affectation::create([
            'agent_id' => $this->enqueteurAgent->id,
            'fonction_id' => $this->enqueteurAgent->fonction_id,
            'quartier_id' => $quartier->id,
            'carre_id' => $carre->id,
            'statut' => \App\Models\Affectation::STATUT_ACTIF,
            'date_debut' => now()->subDay(),
        ]);

        $token = $this->enqueteurUser->createToken('test-token')->plainTextToken;
        $uuid = (string) Str::uuid();

        // 2. Mock Ionic frontend payload with specific camelCase/aliased keys
        $payload = [
            'menages' => [
                [
                    'uuid' => $uuid,
                    'quartierId' => $quartier->id,
                    'carreId' => $carre->id,
                    'chefNom' => 'Sengor',
                    'chefPrenom' => 'Leopold',
                    'chefSexe' => 'M',
                    'chefAge' => 45,
                    'telephonePrincipal' => '0611223344',
                    'situationMatrimoniale' => 'Marié(e)',
                    'chefProfession' => 'Poète',
                    'chefInstruction' => 'Supérieur',
                    'hommes' => 2,
                    'femmes' => 3,
                    'enfants' => 4,
                    'jeunes' => 1,
                    'handicap' => 0,
                    'priorites' => [$besoin->id],
                ]
            ],
            'habitats' => [],
            'operateurs' => [],
        ];

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
                         ->postJson('/api/v1/sync', $payload);

        $response->assertStatus(200);
        $response->assertJsonPath('status', 'success');
        $response->assertJsonPath('data.recensements.0', $uuid);
        $response->assertJsonPath('data.results.0.status', 'accepted');
        $response->assertJsonPath('data.results.0.server_status', 'soumis');
        $this->assertSame([], $response->json('data.results.0.missing_fields'));
        $this->assertDatabaseHas('recensements', ['id' => $uuid, 'adresse' => null]);

        // Check correct mapped database insertion
        $this->assertDatabaseHas('recensements', [
            'id' => $uuid,
            'chef_nom' => 'Sengor',
            'chef_prenom' => 'Leopold',
            'chef_sexe' => 'M',
            'chef_age' => 45,
            'chef_telephone' => '0611223344',
            'observations' => null,
            'adresse' => null,
            'nombre_hommes' => 1,
            'nombre_femmes' => 0,
            'nombre_personnes' => 1,
            'instruction_superieur' => 1, // Auto-computed from level 'Supérieur'
            'instruction_aucun' => 0,
            'quartier_id' => $quartier->id,
            'carre_id' => $carre->id,
            'enqueteur_id' => $this->enqueteurAgent->id,
        ]);
        $this->assertDatabaseHas('membres_menage', [
            'recensement_id' => $uuid,
            'lien' => 'Chef',
            'nom' => 'Sengor',
            'prenom' => 'Leopold',
            'sexe' => 'M',
            'age' => 45,
            'profession' => 'Poète',
            'situation_matrimoniale' => 'Marié(e)',
            'niveau_scolaire' => 'Supérieur',
        ]);
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('membres_menage')->where('recensement_id', $uuid)->count());
        $this->assertDatabaseHas('recensement_besoin_prioritaire', ['recensement_id' => $uuid, 'besoin_id' => $besoin->id]);
    }

    /**
     * Test: Mobile profile update compatibility endpoint (/api/v1/auth/profile).
     */
    public function test_mise_a_jour_profil_api_compatibilite_ionic(): void
    {
        Storage::fake('public');
        $token = $this->enqueteurUser->createToken('test-token')->plainTextToken;

        $avatarFile = UploadedFile::fake()->image('avatar.jpg', 200, 200);

        $payload = [
            'firstname' => 'Émile Nouveau API',
            'lastname' => 'Zola Nouveau API',
            'email' => 'emile.nouveau.api@recensement.gov',
            'telephone' => '0771234567',
            'avatar' => $avatarFile,
        ];

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
                         ->postJson('/api/v1/auth/profile', $payload);

        $response->assertStatus(200);
        $response->assertJsonPath('status', 'success');
        $response->assertJsonPath('data.firstname', 'Émile Nouveau API');
        $response->assertJsonPath('data.email', 'emile.nouveau.api@recensement.gov');

        // Check DB update
        $this->assertDatabaseHas('users', [
            'id' => $this->enqueteurUser->id,
            'firstname' => 'Émile Nouveau API',
            'email' => 'emile.nouveau.api@recensement.gov',
            'telephone' => '0771234567',
        ]);

        $user = User::find($this->enqueteurUser->id);
        $this->assertNotNull($user->avatar);
        $this->assertFileExists(public_path('uploads/avatars/' . $user->avatar));
        
        // Clean up the uploaded file to keep the filesystem clean
        @unlink(public_path('uploads/avatars/' . $user->avatar));
    }
}

