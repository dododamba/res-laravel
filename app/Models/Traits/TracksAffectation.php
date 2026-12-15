<?php

namespace App\Models\Traits;

use App\Models\Affectation;
use App\Models\Parameters\Carre;

/**
 * AFF-001 : à la CRÉATION d'une fiche, mémorise l'affectation en cours de l'enquêteur qui couvre
 * sa localisation. Jamais recalculée : un transfert ne réattribue pas les collectes passées.
 * Aucune affectation correspondante (ex. administrateur) → NULL.
 */
trait TracksAffectation
{
    protected static function bootTracksAffectation(): void
    {
        static::creating(function ($record) {
            if ($record->affectation_id || ! $record->enqueteur_id) {
                return;
            }
            $carreId = $record->carre_id;
            $quartierId = $record->quartier_id ?: ($carreId ? Carre::whereKey($carreId)->value('quartier_id') : null);
            if (! $carreId && ! $quartierId) {
                return;
            }
            $enCours = Affectation::query()->etat('active')->where('agent_id', $record->enqueteur_id)->orderByDesc('date_debut')->get();
            $record->affectation_id = ($carreId ? $enCours->firstWhere('carre_id', $carreId) : null)?->id
                ?? $enCours->first(fn ($a) => ! $a->carre_id && $quartierId && (string) $a->quartier_id === (string) $quartierId)?->id;
        });
    }

    public function affectation()
    {
        return $this->belongsTo(Affectation::class, 'affectation_id');
    }
}
