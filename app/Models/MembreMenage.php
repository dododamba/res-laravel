<?php

namespace App\Models;

use Database\Factories\MembreMenageFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * [DB-005 / DEC-014] Membre d'un ménage (table membres_menage).
 *
 * - id = uuid envoyé par le mobile pour ce membre (idempotence /sync).
 * - Le chef de ménage est le membre dont le lien est « Chef » (LIEN_CHEF) ; la base refuse un
 *   second chef actif dans le même ménage (index unique sur recensement_id + colonne générée est_chef_actif).
 * - est_chef_actif (1 ou NULL) est calculée par la base : jamais assignée par l'application.
 * - version / synced_at : suivi de sync tenu par le serveur (forceFill), non assignables en masse.
 */
class MembreMenage extends Model
{
    /** @use HasFactory<MembreMenageFactory> */
    use HasFactory, SoftDeletes;

    public const LIEN_CHEF = 'Chef';

    protected $table = 'membres_menage';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'recensement_id',
        'ordre',
        'nom',
        'prenom',
        'sexe',
        'age',
        'date_naissance',
        'lien',
        'niveau_scolaire',
        'profession',
        'situation_matrimoniale',
        'telephone',
        'est_handicape',
        'client_updated_at',
        'device_id',
    ];

    protected $casts = [
        'ordre' => 'integer',
        'age' => 'integer',
        'date_naissance' => 'date',
        'est_handicape' => 'boolean',
        'version' => 'integer',
        'client_updated_at' => 'datetime',
        'synced_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (MembreMenage $membre) {
            if (empty($membre->id)) {
                $membre->id = (string) Str::uuid();
            }
        });
    }

    protected static function newFactory(): MembreMenageFactory
    {
        return MembreMenageFactory::new();
    }

    public function recensement()
    {
        return $this->belongsTo(Recensement::class, 'recensement_id');
    }

    /** Vrai si le membre est le chef du ménage (même règle que la colonne générée). */
    public function estChef(): bool
    {
        return Str::lower(trim((string) $this->lien)) === Str::lower(self::LIEN_CHEF);
    }
}
