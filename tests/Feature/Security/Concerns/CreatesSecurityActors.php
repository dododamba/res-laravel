<?php

namespace Tests\Feature\Security\Concerns;

use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Acteurs de test préfixés TEST_ (CLAUDE.md §9) pour les tests de sécurité a03.
 */
trait CreatesSecurityActors
{
    protected function role(string $slug, ?string $name = null): Role
    {
        return Role::firstOrCreate(
            ['slug' => $slug],
            ['id' => (string) Str::uuid(), 'name' => $name ?? $slug, 'description' => 'TEST_'.$slug]
        );
    }

    protected function makeUser(string $roleSlug, array $attributes = []): User
    {
        $user = User::create(array_merge([
            'id' => (string) Str::uuid(),
            'email' => 'test_'.strtolower(Str::random(8)).'@test.local',
            'password' => bcrypt('TEST_password123'),
            'firstname' => 'TEST_'.$roleSlug,
            'lastname' => 'TEST_User',
            'is_verified' => true,
            'is_active' => true,
            'status' => 'active',
        ], $attributes));

        $user->roles()->attach($this->role($roleSlug)->id);

        return $user->fresh();
    }

    protected function tokenFor(User $user): string
    {
        return $user->createToken('TEST_token')->plainTextToken;
    }

    /** Oublie l'utilisateur mis en cache par le guard entre deux requêtes d'un même test. */
    protected function resetAuth(): void
    {
        $this->app['auth']->forgetGuards();
    }
}
