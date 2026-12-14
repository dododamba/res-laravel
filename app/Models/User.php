<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\PersonalAccessToken;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * Les attributs assignables en masse.
     */
    protected $fillable = [
        'uuid',
        'email',
        'password',
        'avatar',
        'firstname',
        'lastname',
        'is_verified',
        'slug',
        'telephone',
        'fonction',
        'status',
        'is_active',
        'is_locked',
        'login_attempts',
        'locked_until',
        'last_login',
    ];

    /**
     * Les attributs masqués pour la sérialisation.
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Les attributs castés dans des types natifs.
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'is_verified' => 'boolean',
        'is_active' => 'boolean',
        'is_locked' => 'boolean',
        'locked_until' => 'datetime',
        'last_login' => 'datetime',
        // DB-021 : non assignable en masse (absent de $fillable), à poser explicitement.
        'must_change_password' => 'boolean',
    ];

    protected static function booted()
    {
        static::creating(function (User $user) {
            if (empty($user->uuid)) {
                $user->uuid = (string) Str::uuid();
            }
            if (empty($user->id)) {
                $user->id = $user->uuid;
            }
            if (empty($user->slug)) {
                $user->slug = 'uuid-'.Str::random(10);
            }
        });

        // SEC-023 : un changement de mot de passe (profil, administration API ou web, commande)
        // révoque tous les jetons Sanctum du compte, sauf le jeton avec lequel l'utilisateur
        // vient lui-même de changer son mot de passe (il reste connecté sur cet appareil).
        static::updated(function (User $user) {
            if (! $user->wasChanged('password')) {
                return;
            }

            $actor = Auth::user();
            $current = ($actor instanceof self && $actor->is($user) && method_exists($actor, 'currentAccessToken'))
                ? $actor->currentAccessToken()
                : null;

            $user->tokens()
                ->when($current instanceof PersonalAccessToken, fn ($q) => $q->whereKeyNot($current->getKey()))
                ->delete();
        });
    }

    /**
     * Relation One-to-One avec le profil d'Agent (Enquêteur, Délégué, etc.)
     */
    public function agent()
    {
        return $this->hasOne(Agent::class, 'user_id');
    }

    /**
     * Surcharges individuelles de permissions spécifiques (Surcharge du PermissionVoter Symfony)
     */
    public function permissions()
    {
        return $this->belongsToMany(Permission::class, 'user_permissions', 'user_id', 'permission_id')
            ->withPivot('is_granted')
            ->withTimestamps();
    }

    /**
     * Rôles de l'utilisateur (Intégration personnalisée ou avec Spatie)
     */
    public function roles()
    {
        return $this->belongsToMany(Role::class, 'user_roles', 'user_id', 'role_id');
    }

    /**
     * Vérifie si l'utilisateur possède l'un des rôles spécifiés.
     */
    public function hasRole($roles): bool
    {
        if (is_array($roles)) {
            foreach ($roles as $role) {
                if ($this->hasRole($role)) {
                    return true;
                }
            }

            return false;
        }

        return $this->roles()->where(function ($q) use ($roles) {
            $slugified = Str::slug($roles);
            $q->where('slug', $roles)
                ->orWhere('name', $roles)
                ->orWhere('slug', $slugified)
                ->orWhere('name', 'like', "%{$roles}%");
        })->exists();
    }
}
