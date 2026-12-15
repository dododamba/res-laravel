<?php

namespace App\Models;

use App\Enums\EntrepriseTaille;
use App\Enums\OperateurStatut;
use App\Models\Traits\HasUserFilter;
use App\Models\Traits\TracksAffectation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class Operateur extends Model implements HasMedia
{
    use HasUserFilter, InteractsWithMedia, SoftDeletes, TracksAffectation;

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * BE-014 : les agents du circuit de validation ne sont jamais affectés en masse
     * (ils sont posés explicitement par les contrôleurs et le workflow). « statut » reste
     * assignable car la synchronisation mobile (SyncApiController) le fixe via fill().
     */
    protected $guarded = ['enqueteur_id', 'validateur_id', 'deleted_at',
        // DB-004 : suivi de sync tenu par le serveur, jamais repris du corps envoyé par le mobile.
        'version', 'synced_at', 'sync_hash',
        // AFF-001 : posée par le serveur à la création de la fiche.
        'affectation_id'];

    protected $casts = [
        'statut' => OperateurStatut::class,
        'taille' => EntrepriseTaille::class,
        'gps_latitude' => 'float',
        'gps_longitude' => 'float',
        'gps_precision' => 'float',
        'gps_date_capture' => 'datetime',
        'effectif_hommes' => 'integer',
        'effectif_femmes' => 'integer',
        'effectif_total' => 'integer',
        'effectif_permanents' => 'integer',
        'effectif_temporaires' => 'integer',
        'version' => 'integer',
        'client_updated_at' => 'datetime',
        'synced_at' => 'datetime',
        'date_creation_activite' => 'date',
        // DEC-019 : fiche incomplète
        'est_incomplet' => 'boolean',
        'champs_manquants' => 'array',
    ];

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('photos_commerce')
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp']);

        $this->addMediaCollection('documents_commerciaux')
            ->acceptsMimeTypes(['application/pdf', 'image/jpeg', 'image/png']);
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion('thumb')
            ->width(150)
            ->height(150)
            ->sharpen(10);
    }

    /**
     * Rattachement facultatif au Recensement de ménage d'origine.
     */
    public function recensement()
    {
        return $this->belongsTo(Recensement::class, 'recensement_id');
    }

    /**
     * Catégorie d'activité ou secteur économique de l'opérateur.
     */
    public function categorie()
    {
        return $this->belongsTo(Parameters\CategorieOperateur::class, 'categorie_id');
    }

    /**
     * Campagne de recensement associée.
     */
    public function campagne()
    {
        return $this->belongsTo(Campagne::class, 'campagne_id');
    }

    /**
     * Localisation administrative fine.
     */
    public function quartier()
    {
        return $this->belongsTo(Parameters\Quartier::class, 'quartier_id');
    }

    public function carre()
    {
        return $this->belongsTo(Parameters\Carre::class, 'carre_id');
    }

    public function secteur()
    {
        return $this->belongsTo(Parameters\Secteur::class, 'secteur_id');
    }

    public function avenue()
    {
        return $this->belongsTo(Parameters\Avenue::class, 'avenue_id');
    }

    /**
     * Agents impliqués (enquêteur de saisie et validateur final).
     */
    public function enqueteur()
    {
        return $this->belongsTo(Agent::class, 'enqueteur_id');
    }

    public function validateur()
    {
        return $this->belongsTo(Agent::class, 'validateur_id');
    }

    /**
     * Historique d'états d'instruction.
     */
    public function historiques()
    {
        return $this->hasMany(HistoriqueOperateur::class, 'operateur_id')->orderBy('created_at', 'desc');
    }

    /**
     * Taxes affectées à l'opérateur.
     */
    public function taxesAffectees()
    {
        return $this->hasMany(TaxeOperateur::class, 'operateur_id')->orderBy('date_limite', 'asc');
    }

    /**
     * Ensemble des paiements effectués par l'opérateur via ses taxes affectées.
     */
    public function paiements()
    {
        return $this->hasManyThrough(PaiementTaxe::class, TaxeOperateur::class, 'operateur_id', 'taxe_operateur_id');
    }

    public function getTotalDuAttribute(): float
    {
        return (float) $this->taxesAffectees()->sum('montant_attendu');
    }

    public function getTotalPayeAttribute(): float
    {
        return (float) $this->taxesAffectees()->sum('montant_paye');
    }

    public function getResteAPayerAttribute(): float
    {
        return (float) $this->taxesAffectees()->sum('reste_a_payer');
    }

    public function getTauxRecouvrementAttribute(): float
    {
        $du = $this->total_du;
        if ($du <= 0) {
            return 100.0;
        }

        return round(($this->total_paye / $du) * 100, 2);
    }
}
