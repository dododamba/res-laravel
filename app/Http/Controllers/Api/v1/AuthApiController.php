<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use App\Http\Resources\ApiError;
use Illuminate\Validation\ValidationException;
use Carbon\Carbon;

class AuthApiController extends Controller
{
    use ApiResponse; // Fournit buildResponse() unifié pour l'API v1

    /** SEC-010 : échecs autorisés par couple (identifiant, IP) sur la fenêtre ci-dessous. */
    private const MAX_FAILED_PER_ACCOUNT_IP = 5;
    private const FAILED_WINDOW_SECONDS = 900;
    /** SEC-010 : plafond d'échecs par identifiant, toutes IP confondues (anti force brute distribuée). */
    private const MAX_FAILED_PER_ACCOUNT = 50;
    private const ACCOUNT_WINDOW_SECONDS = 3600;

    /**
     * Endpoint API : Connexion d'un Agent d'Enquêtes (Mobile / Web API)
     *
     * SEC-010 : message d'échec unique (pas d'énumération des comptes), limitation des échecs
     * par (identifiant + IP) et par identifiant, plus de verrouillage persistant du compte
     * déclenchable par un tiers. Le débit global par IP est limité par la route (throttle:api-login).
     */
    public function login(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required_without:username|email',
            'username' => 'required_without:email',
            'password' => 'required|string',
        ]);

        $email = (string) ($request->input('email') ?? $request->input('username'));
        $password = (string) $request->input('password');

        $identity = sha1(Str::lower(trim($email)));
        $pairKey = 'api-login-fail:'.$identity.'|'.$request->ip();
        $accountKey = 'api-login-fail-account:'.$identity;

        if (RateLimiter::tooManyAttempts($pairKey, self::MAX_FAILED_PER_ACCOUNT_IP)
            || RateLimiter::tooManyAttempts($accountKey, self::MAX_FAILED_PER_ACCOUNT)) {
            $retryAfter = max(RateLimiter::availableIn($pairKey), RateLimiter::availableIn($accountKey), 1);

            return ApiError::make(
                $request,
                429,
                'Trop de tentatives de connexion. Réessayez dans '.(int) ceil($retryAfter / 60).' minute(s).',
                [],
                'too_many_attempts',
                ['Retry-After' => $retryAfter]
            );
        }

        $user = User::where('email', $email)->first();

        // Même coût de calcul que le compte existe ou non (pas d'énumération par la durée).
        $valid = $user
            ? Hash::check($password, $user->password)
            : (Hash::make($password) && false);

        if (! $valid) {
            RateLimiter::hit($pairKey, self::FAILED_WINDOW_SECONDS);
            RateLimiter::hit($accountKey, self::ACCOUNT_WINDOW_SECONDS);

            return ApiError::make($request, 401, 'Identifiants de connexion incorrects.', [], 'invalid_credentials');
        }

        RateLimiter::clear($pairKey);

        // Les contrôles d'état du compte ne sont révélés qu'à qui détient le bon mot de passe.
        // Verrou éventuellement posé par la connexion web (LoginController, périmètre a01).
        if ($user->is_locked && $user->locked_until && Carbon::now()->lessThan($user->locked_until)) {
            return ApiError::make(
                $request,
                403,
                'Ce compte est temporairement verrouillé. Veuillez réessayer plus tard ou contacter votre administrateur.',
                [],
                'account_locked'
            );
        }

        if (! $user->is_active || $user->status !== 'active') {
            return ApiError::make(
                $request,
                403,
                'Votre compte utilisateur est suspendu ou inactif. Veuillez contacter votre administrateur.',
                [],
                'account_inactive'
            );
        }

        // 5. Succès de la connexion : réinitialiser le compteur d'échecs et enregistrer le login
        $user->is_locked = false;
        $user->locked_until = null;
        $user->login_attempts = 0;
        $user->last_login = Carbon::now();
        $user->save();

        // 6. Génération du Token d'accès sécurisé Sanctum (Remplacement de LexikJWT)
        $agent = $user->agent;
        $roleName = $user->roles()->first()?->name ?? 'Utilisateur';
        
        $newToken = $user->createToken('survey-mobile-token', [
            'survey:submit',
            'survey:read'
        ]);
        $token = $newToken->plainTextToken;

        // SEC-009 : date d'expiration du jeton (config/sanctum.php `expiration`, minutes), null si illimité.
        $expiration = config('sanctum.expiration');
        $expiresAt = $expiration ? $newToken->accessToken->created_at->copy()->addMinutes((int) $expiration)->toIso8601String() : null;

        return $this->buildResponse(
            success: true,
            message: "Connexion réussie.",
            data: [
                'token' => $token,
                'token_type' => 'Bearer',
                'expires_at' => $expiresAt,
                'user' => [
                    'id' => $user->id,
                    'email' => $user->email,
                    'firstname' => $user->firstname,
                    'lastname' => $user->lastname,
                    'fullname' => trim("{$user->firstname} {$user->lastname}"),
                    'telephone' => $user->telephone,
                    'role' => $roleName,
                    'agent_matricule' => $agent ? $agent->matricule : null,
                    'agent_id' => $agent ? $agent->id : null,
                    'avatar' => $user->avatar ? asset('uploads/avatars/' . $user->avatar) : null,
                ]
            ]
        );
    }

    /**
     * Endpoint API : Déconnexion — SEC-009. Révoque le jeton présenté (les autres appareils
     * de l'utilisateur restent connectés). Idempotent côté client : un jeton déjà révoqué
     * reçoit 401, que le mobile traite comme une déconnexion.
     */
    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()?->currentAccessToken();

        if ($token instanceof \Laravel\Sanctum\PersonalAccessToken) {
            $token->delete();
        }

        return $this->buildResponse(success: true, message: "Déconnexion effectuée.", data: null);
    }

    /**
     * Endpoint API : Profil de l'Agent d'Enquêtes connecté (Mobile / Web API)
     */
    public function profile(): JsonResponse
    {
        $user = auth()->user();
        $agent = $user->agent;
        $roleName = $user->roles()->first()?->name ?? 'Utilisateur';

        return $this->buildResponse(
            success: true,
            message: "Profil récupéré avec succès.",
            data: [
                'id' => $user->id,
                'email' => $user->email,
                'firstname' => $user->firstname,
                'lastname' => $user->lastname,
                'fullname' => trim("{$user->firstname} {$user->lastname}"),
                'telephone' => $user->telephone,
                'role' => $roleName,
                'agent_matricule' => $agent ? $agent->matricule : null,
                'agent_id' => $agent ? $agent->id : null,
                'avatar' => $user->avatar ? asset('uploads/avatars/' . $user->avatar) : null,
            ]
        );
    }

    /**
     * Endpoint API : Modifier le profil de l'Agent d'Enquêtes connecté (Mobile)
     */
    public function updateProfile(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = auth()->user();

        $request->validate([
            'email' => 'required|email|max:180|unique:users,email,' . $user->id,
            'firstname' => 'nullable|string|max:255',
            'lastname' => 'nullable|string|max:255',
            'telephone' => 'nullable|string|max:50',
            'password' => 'nullable|string|min:8|confirmed',
            'avatar' => 'nullable|image|max:2048', // Max 2Mo
        ]);

        \Illuminate\Support\Facades\DB::transaction(function () use ($request, $user) {
            $user->fill($request->only('email', 'firstname', 'lastname', 'telephone'));

            // Gestion du mot de passe
            if ($request->filled('password')) {
                $user->password = Hash::make($request->input('password'));
            }

            // Gestion de l'image de profil (Avatar)
            if ($request->hasFile('avatar')) {
                $file = $request->file('avatar');
                $filename = (string) \Illuminate\Support\Str::uuid() . '.' . $file->getClientOriginalExtension();
                // Ensure directory exists
                $destinationPath = public_path('uploads/avatars');
                if (!file_exists($destinationPath)) {
                    mkdir($destinationPath, 0755, true);
                }
                $file->move($destinationPath, $filename);
                $user->avatar = $filename;
            }

            $user->save();

            // Règle métier Symfony : Si un Agent physique est lié, synchroniser sa fiche civile
            if ($user->agent && $user->agent->personne) {
                $user->agent->personne->update([
                    'email' => $user->email,
                    'prenom' => $user->firstname ?? $user->agent->personne->prenom,
                    'nom' => $user->lastname ?? $user->agent->personne->nom,
                    'telephone' => $user->telephone ?? $user->agent->personne->telephone,
                ]);
            }
        });

        $agent = $user->agent;
        $roleName = $user->roles()->first()?->name ?? 'Utilisateur';

        return $this->buildResponse(
            success: true,
            message: "Profil mis à jour avec succès.",
            data: [
                'id' => $user->id,
                'email' => $user->email,
                'firstname' => $user->firstname,
                'lastname' => $user->lastname,
                'fullname' => trim("{$user->firstname} {$user->lastname}"),
                'telephone' => $user->telephone,
                'role' => $roleName,
                'agent_matricule' => $agent ? $agent->matricule : null,
                'agent_id' => $agent ? $agent->id : null,
                'avatar' => $user->avatar ? asset('uploads/avatars/' . $user->avatar) : null,
            ]
        );
    }
}
