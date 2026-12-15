<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use LogicException;

/** Journal des affectations (AFF-001) : lignes ajoutées seulement, jamais modifiées ni supprimées. */
class AffectationHistorique extends Model
{
    public const UPDATED_AT = null;

    public const LIBELLES = [
        'creation' => 'Création', 'modification' => 'Modification', 'transfert_sortant' => 'Transfert vers une autre zone',
        'transfert_entrant' => 'Arrivée par transfert', 'suspension' => 'Suspension', 'reprise' => 'Reprise',
        'cloture' => 'Clôture', 'revocation' => 'Révocation',
    ];

    protected $table = 'affectation_historiques';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = [];

    protected $casts = ['avant' => 'array', 'apres' => 'array', 'created_at' => 'datetime'];

    protected static function booted()
    {
        static::creating(function (self $row) {
            $row->id = $row->id ?: (string) Str::uuid();
        });
        static::updating(fn () => throw new LogicException("L'historique des affectations ne se modifie pas."));
        static::deleting(fn () => throw new LogicException("L'historique des affectations ne se supprime pas."));
    }

    public function affectation()
    {
        return $this->belongsTo(Affectation::class, 'affectation_id');
    }

    public function libelle(): string
    {
        return self::LIBELLES[$this->action] ?? $this->action;
    }
}
