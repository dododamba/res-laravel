<?php

namespace App\Models;

use App\Enums\MaisonStatut;
use App\Models\Traits\HasUserFilter;
use App\Models\Traits\TracksAffectation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class Maison extends Model implements HasMedia
{
    use SoftDeletes, HasUserFilter, InteractsWithMedia, TracksAffectation;

    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'id',
        'numero_porte',
        'adresse',
        'nombre_hommes',
        'nombre_femmes',
        'nombre_enfants',
        // FORM-001 : quartier de la fiche (le carré est facultatif)
        'quartier_id',
        'carre_id',
        'recensement_id',
        'reference_cadastrale',
        'usage_principal_id',
        'type_construction_id',
        'annee_construction',
        'nombre_pieces',
        'nombre_etages',
        'occupation',
        'materiau_murs',
        'materiau_toiture',
        'materiau_sol',
        'etat_general',
        'statut_foncier_id',
        'source_eau_id',
        'source_energie_id',
        'assainissement_id',
        'gestion_dechet_id',
        'acces_voirie',
        'acces_internet',
        'gps_latitude',
        'gps_longitude',
        'gps_altitude',
        'gps_precision',
        'gps_date_capture',
        'statut',
        'enqueteur_id',
        'controleur_id',
        'validateur_id',
        'proprietaire_nom',
        'proprietaire_telephone',
        // DB-004 (version, synced_at, sync_hash : tenus par le serveur, non assignables en masse)
        'client_updated_at',
        'device_id',
        // DB-005 : champs mobiles auparavant perdus
        'titre_foncier',
        'permis_construire',
        // DEC-019 : fiche incomplète
        'est_incomplet',
        'champs_manquants',
    ];

    protected $casts = [
        'statut' => MaisonStatut::class,
        'numero_porte' => 'string',
        'annee_construction' => 'integer',
        'nombre_pieces' => 'integer',
        'nombre_etages' => 'integer',
        'nombre_hommes' => 'integer',
        'nombre_femmes' => 'integer',
        'nombre_enfants' => 'integer',
        'gps_latitude' => 'float',
        'gps_longitude' => 'float',
        'gps_altitude' => 'float',
        'gps_precision' => 'float',
        'gps_date_capture' => 'datetime',
        'version' => 'integer',
        'client_updated_at' => 'datetime',
        'synced_at' => 'datetime',
        // DEC-019 : fiche incomplète
        'est_incomplet' => 'boolean',
        'champs_manquants' => 'array',
    ];

    protected static function booted()
    {
        static::creating(function (Maison $maison) {
            if (empty($maison->id)) {
                $maison->id = (string) \Illuminate\Support\Str::uuid();
            }
        });
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('photos_habitation')
             ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp']);

        $this->addMediaCollection('documents_cadastre')
             ->acceptsMimeTypes(['application/pdf', 'image/jpeg', 'image/png']);
    }

    public function registerMediaConversions(Media $media = null): void
    {
        $this->addMediaConversion('thumb')
             ->width(150)
             ->height(150)
             ->sharpen(10);
    }

    /**
     * Le carré géographique auquel appartient l'habitation.
     */
    public function carre()
    {
        return $this->belongsTo(Parameters\Carre::class, 'carre_id');
    }

    /**
     * Le quartier enregistré sur la fiche (FORM-001). NULL sur les fiches antérieures : voir quartierRattache().
     */
    public function quartier()
    {
        return $this->belongsTo(Parameters\Quartier::class, 'quartier_id');
    }

    /** Quartier de l'habitation : celui de son carré s'il est connu, sinon celui de la fiche. */
    public function quartierRattache(): ?Parameters\Quartier
    {
        return $this->carre?->quartier ?? $this->quartier;
    }

    /** Habitations d'un ou plusieurs quartiers, avec ou sans carré. */
    public function scopeDansQuartiers(Builder $query, array $quartierIds): Builder
    {
        return $query->where(fn ($q) => $q
            ->whereHas('carre', fn ($c) => $c->whereIn('quartier_id', $quartierIds))
            ->orWhere(fn ($s) => $s->whereNull($this->qualifyColumn('carre_id'))->whereIn($this->qualifyColumn('quartier_id'), $quartierIds)));
    }

    /**
     * Le recensement de ménage associé si existant.
     */
    public function recensement()
    {
        return $this->belongsTo(Recensement::class, 'recensement_id');
    }

    /**
     * L'enquêteur ayant créé la fiche.
     */
    public function enqueteur()
    {
        return $this->belongsTo(Agent::class, 'enqueteur_id');
    }

    /**
     * Le contrôleur assigné.
     */
    public function controleur()
    {
        return $this->belongsTo(Agent::class, 'controleur_id');
    }

    /**
     * Le validateur de la fiche.
     */
    public function validateur()
    {
        return $this->belongsTo(Agent::class, 'validateur_id');
    }

    /**
     * Historiques des modifications d'états d'habitations.
     */
    public function historiques()
    {
        return $this->hasMany(HistoriqueMaison::class, 'maison_id')->orderBy('created_at', 'desc');
    }

    public function usagePrincipal()
    {
        return $this->belongsTo(Parameters\CategorieActivite::class, 'usage_principal_id');
    }

    public function typeConstruction()
    {
        return $this->belongsTo(Parameters\TypeBatiment::class, 'type_construction_id');
    }

    public function statutFoncier()
    {
        return $this->belongsTo(Parameters\TypePropriete::class, 'statut_foncier_id');
    }

    public function sourceEau()
    {
        return $this->belongsTo(Parameters\SourceEau::class, 'source_eau_id');
    }

    public function sourceEnergie()
    {
        return $this->belongsTo(Parameters\SourceEnergie::class, 'source_energie_id');
    }

    public function assainissement()
    {
        return $this->belongsTo(Parameters\Assainissement::class, 'assainissement_id');
    }

    public function gestionDechet()
    {
        return $this->belongsTo(Parameters\GestionDechet::class, 'gestion_dechet_id');
    }
}
