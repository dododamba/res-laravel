<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Affectation extends Model
{
    /**
     * Valeur réellement écrite pour une affectation en cours (défaut de la colonne
     * `affectations.statut` et valeur posée par AdminApi, Quartier et Carre). BE-003.
     */
    public const STATUT_ACTIF = 'actif';

    public const STATUT_SUSPENDU = 'suspendu';

    public const STATUT_TERMINE = 'termine';

    public const STATUT_REVOQUE = 'revoque';

    /** Statuts « ouverts » : l'affectation occupe l'agent ('Active' = ancienne valeur, DEC-039). */
    public const STATUTS_OUVERTS = [self::STATUT_ACTIF, 'Active', self::STATUT_SUSPENDU];

    /** Fonctions d'encadrement posées depuis les écrans Quartier / Carré, distinctes du travail d'enquête. */
    public const FONCTIONS_ENCADREMENT = ['DELEGUE', 'CHEF_CARRE'];

    /** État réel (statut + dates) → libellé. */
    public const ETATS = [
        'active' => 'Active', 'future' => 'À venir', 'suspendue' => 'Suspendue',
        'terminee' => 'Terminée', 'revoquee' => 'Révoquée',
    ];

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'agent_id',
        'fonction_id',
        'quartier_id',
        'carre_id',
        'secteur_id',
        'campagne_id',
        'date_debut',
        'date_fin',
        'motif',
        'statut',
        'responsable',
        'assigned_by',
        'affectation_precedente_id',
    ];

    protected $casts = [
        'date_debut' => 'datetime',
        'date_fin' => 'datetime',
    ];

    protected static function booted()
    {
        static::creating(function (Affectation $aff) {
            if (empty($aff->id)) {
                $aff->id = (string) Str::uuid();
            }
        });
    }

    /**
     * L'agent affecté.
     */
    public function agent()
    {
        return $this->belongsTo(Agent::class, 'agent_id');
    }

    /**
     * La fonction de l'agent durant cette affectation.
     */
    public function fonction()
    {
        return $this->belongsTo(Parameters\Fonction::class, 'fonction_id');
    }

    /**
     * Quartier d'affectation facultatif.
     */
    public function quartier()
    {
        return $this->belongsTo(Parameters\Quartier::class, 'quartier_id');
    }

    /**
     * Carré d'affectation facultatif.
     */
    public function carre()
    {
        return $this->belongsTo(Parameters\Carre::class, 'carre_id');
    }

    /**
     * Secteur d'affectation facultatif.
     */
    public function secteur()
    {
        return $this->belongsTo(Parameters\Secteur::class, 'secteur_id');
    }

    /**
     * Campagne d'affectation.
     */
    public function campagne()
    {
        return $this->belongsTo(Campagne::class, 'campagne_id');
    }

    /** Auteur de l'affectation (compte du responsable). */
    public function auteur()
    {
        return $this->belongsTo(User::class, 'assigned_by')->withTrashed();
    }

    /** Affectation remplacée par celle-ci lors d'un transfert. */
    public function precedente()
    {
        return $this->belongsTo(self::class, 'affectation_precedente_id');
    }

    public function historiques()
    {
        return $this->hasMany(AffectationHistorique::class, 'affectation_id')->orderByDesc('created_at');
    }

    /** État réel : le statut enregistré, corrigé par les dates. */
    public function etat(): string
    {
        if ($this->statut === self::STATUT_REVOQUE) {
            return 'revoquee';
        }
        if (! in_array($this->statut, self::STATUTS_OUVERTS, true) || ($this->date_fin && $this->date_fin->isPast())) {
            return 'terminee';
        }
        if ($this->statut === self::STATUT_SUSPENDU) {
            return 'suspendue';
        }

        return $this->date_debut && $this->date_debut->isFuture() ? 'future' : 'active';
    }

    public function etatLibelle(): string
    {
        return self::ETATS[$this->etat()];
    }

    public function estOuverte(): bool
    {
        return in_array($this->etat(), ['active', 'future', 'suspendue'], true);
    }

    /** Filtre SQL équivalent à etat(). */
    public function scopeEtat(Builder $query, string $etat): Builder
    {
        $nonFinie = fn ($q) => $q->whereNull('date_fin')->orWhere('date_fin', '>=', now());

        return match ($etat) {
            'active' => $query->whereIn('statut', [self::STATUT_ACTIF, 'Active'])->where('date_debut', '<=', now())->where($nonFinie),
            'future' => $query->whereIn('statut', [self::STATUT_ACTIF, 'Active'])->where('date_debut', '>', now())->where($nonFinie),
            'suspendue' => $query->where('statut', self::STATUT_SUSPENDU)->where($nonFinie),
            'revoquee' => $query->where('statut', self::STATUT_REVOQUE),
            'terminee' => $query->where('statut', '!=', self::STATUT_REVOQUE)->where(fn ($q) => $q
                ->whereNotIn('statut', self::STATUTS_OUVERTS)->orWhere('date_fin', '<', now())),
            default => $query,
        };
    }
}
