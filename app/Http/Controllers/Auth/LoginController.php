<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureAccountIsActive;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class LoginController extends Controller
{
    /** Seuils identiques à l'API (AuthApiController, SEC-010). */
    private const MAX_FAILED_PER_ACCOUNT_IP = 5;

    private const FAILED_WINDOW_SECONDS = 900;

    private const MAX_FAILED_PER_ACCOUNT = 50;

    private const ACCOUNT_WINDOW_SECONDS = 3600;

    private const FAILED_MESSAGE = 'Ces identifiants ne correspondent pas à nos enregistrements.';

    /**
     * Affiche le formulaire de connexion.
     */
    public function showLoginForm()
    {
        return view('auth.login');
    }

    /**
     * Gère la tentative de connexion de l'utilisateur.
     */
    public function login(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        $email = (string) $request->input('email');
        $password = (string) $request->input('password');

        // SEC-023 : aligné sur l'API (SEC-010). Les échecs sont limités par RateLimiter
        // (identifiant+IP, puis identifiant seul) au lieu d'un verrou persistant que n'importe
        // qui pouvait déclencher ; message d'échec unique, sans compteur de tentatives.
        $identity = sha1(Str::lower(trim($email)));
        $pairKey = 'web-login-fail:'.$identity.'|'.$request->ip();
        $accountKey = 'web-login-fail-account:'.$identity;

        if (RateLimiter::tooManyAttempts($pairKey, self::MAX_FAILED_PER_ACCOUNT_IP)
            || RateLimiter::tooManyAttempts($accountKey, self::MAX_FAILED_PER_ACCOUNT)) {
            $retryAfter = max(RateLimiter::availableIn($pairKey), RateLimiter::availableIn($accountKey), 1);

            return back()->withInput($request->only('email'))->withErrors([
                'email' => 'Trop de tentatives de connexion. Réessayez dans '.(int) ceil($retryAfter / 60).' minute(s).',
            ]);
        }

        $user = User::where('email', $email)->first();

        // Même coût de calcul que le compte existe ou non (pas d'énumération par la durée).
        $valid = $user
            ? Hash::check($password, $user->password)
            : (Hash::make($password) && false);

        if (! $valid) {
            RateLimiter::hit($pairKey, self::FAILED_WINDOW_SECONDS);
            RateLimiter::hit($accountKey, self::ACCOUNT_WINDOW_SECONDS);

            return back()->withInput($request->only('email'))->withErrors([
                'email' => self::FAILED_MESSAGE,
            ]);
        }

        RateLimiter::clear($pairKey);

        // L'état du compte n'est révélé qu'à qui détient le bon mot de passe.
        // Un verrou posé avant ce correctif reste honoré jusqu'à son expiration.
        if ($user->is_locked && $user->locked_until && Carbon::now()->lessThan($user->locked_until)) {
            return back()->withInput($request->only('email'))->withErrors([
                'email' => 'Ce compte est temporairement verrouillé. Veuillez réessayer plus tard ou contacter votre administrateur.',
            ]);
        }

        if (! $user->is_active || $user->status !== 'active') {
            return back()->withInput($request->only('email'))->withErrors([
                'email' => 'Votre compte d\'accès est inactif ou suspendu. Veuillez contacter votre administrateur.',
            ]);
        }

        // SEC-025 : même règle que l'API (agent suspendu/inactif refusé même si l'utilisateur est actif).
        if (! EnsureAccountIsActive::isAccountActive($user)) {
            return back()->withInput($request->only('email'))->withErrors([
                'email' => 'Votre compte d\'accès est inactif ou suspendu. Veuillez contacter votre administrateur.',
            ]);
        }

        // 5. Connexion réussie : Réinitialiser les compteurs de sécurité et logger la connexion
        $user->is_locked = false;
        $user->locked_until = null;
        $user->login_attempts = 0;
        $user->last_login = Carbon::now();
        $user->save();

        // 6. Connecter physiquement l'utilisateur et régénérer sa session
        Auth::login($user, $request->filled('remember'));
        $request->session()->regenerate();

        return redirect()->intended(route('dashboard'))
            ->with('success', "Ravi de vous revoir, {$user->firstname} ! Connexion établie avec succès.");
    }

    /**
     * Déconnecte l'utilisateur.
     */
    public function logout(Request $request)
    {
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')
            ->with('success', 'Vous avez été déconnecté avec succès de la plateforme de bureau.');
    }
}
