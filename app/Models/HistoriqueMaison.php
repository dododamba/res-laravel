<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class HistoriqueMaison extends Model
{
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'id',
        'maison_id',
        'action',
        'details',
        'user_identifier',
        // DB-004 / DEC-010 : historisation d'une resoumission terrain
        'statut_precedent',
        'statut_nouveau',
        'source',
        'validateur_precedent_id',
        'date_validation_precedente',
    ];

    protected $casts = [
        'details' => 'array',
        'date_validation_precedente' => 'datetime',
    ];

    protected static function booted()
    {
        static::creating(function (HistoriqueMaison $hist) {
            if (empty($hist->id)) {
                $hist->id = (string) Str::uuid();
            }
        });
    }

    /**
     * Fiche d'habitation associée.
     */
    public function maison()
    {
        return $this->belongsTo(Maison::class, 'maison_id');
    }
}
