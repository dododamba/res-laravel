<?php

namespace App\Console\Commands;

use App\Models\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

/**
 * OPS-014 : création du super-administrateur initial en environnement réel.
 *
 * Les seeders ne créent plus de compte hors local/testing (OPS-009). Cette commande :
 * - demande le mot de passe de façon masquée (deux saisies) ; l'option --password est
 *   réservée aux scripts de test/CI (elle laisse une trace dans l'historique du shell) ;
 * - refuse si l'email existe déjà (aucune modification : idempotente) ;
 * - refuse si le rôle ROLE_SUPER_ADMIN n'existe pas (référentiels non initialisés) ;
 * - n'affiche jamais le mot de passe.
 */
class CreateAdminCommand extends Command
{
    protected $signature = 'app:create-admin
        {email : Adresse email (identifiant de connexion)}
        {--firstname= : Prénom}
        {--lastname= : Nom}
        {--password= : Mot de passe (tests/CI uniquement ; sinon saisie masquée)}';

    protected $description = 'Crée le compte super-administrateur initial (refuse si l\'email existe déjà)';

    public const ROLE_SLUG = 'ROLE_SUPER_ADMIN';

    public function handle(): int
    {
        $email = strtolower(trim((string) $this->argument('email')));

        if (User::withTrashed()->where('email', $email)->exists()) {
            $this->error("Un compte existe déjà avec l'email {$email}. Aucune modification effectuée.");

            return self::FAILURE;
        }

        $role = Role::where('slug', self::ROLE_SLUG)->first();
        if (! $role) {
            $this->error('Le rôle '.self::ROLE_SLUG.' est absent. Initialisez d\'abord les référentiels : php artisan db:seed --class=RoleAndPermissionSeeder');

            return self::FAILURE;
        }

        $firstname = $this->option('firstname') ?? $this->ask('Prénom');
        $lastname = $this->option('lastname') ?? $this->ask('Nom');

        $password = $this->option('password');
        if ($password === null) {
            $password = (string) $this->secret('Mot de passe (12 caractères minimum, lettres et chiffres)');
            $confirmation = (string) $this->secret('Confirmez le mot de passe');
            if (! hash_equals($password, $confirmation)) {
                $this->error('Les deux saisies du mot de passe sont différentes. Aucune modification effectuée.');

                return self::FAILURE;
            }
        } else {
            $this->warn('Option --password utilisée : réservée aux tests/CI (le mot de passe reste dans l\'historique du shell).');
        }

        $validator = Validator::make(
            ['email' => $email, 'firstname' => $firstname, 'lastname' => $lastname, 'password' => $password],
            [
                'email' => ['required', 'email', 'max:180'],
                'firstname' => ['required', 'string', 'max:100'],
                'lastname' => ['required', 'string', 'max:100'],
                'password' => ['required', 'string', Password::min(12)->letters()->numbers()],
            ]
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }
            $this->error('Aucune modification effectuée.');

            return self::FAILURE;
        }

        $user = DB::transaction(function () use ($email, $firstname, $lastname, $password, $role) {
            $user = User::create([
                'email' => $email,
                'password' => $password, // cast « hashed » du modèle User
                'firstname' => $firstname,
                'lastname' => $lastname,
                'is_verified' => true,
                'is_active' => true,
                'status' => 'active',
                'is_locked' => false,
                'login_attempts' => 0,
            ]);
            $user->roles()->syncWithoutDetaching([$role->id]);

            return $user;
        });

        $this->info("Super-administrateur créé : {$user->email}.");

        return self::SUCCESS;
    }
}
