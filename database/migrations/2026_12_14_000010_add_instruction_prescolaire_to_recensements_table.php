<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * [DB-005 / DEC-045 (c) / DEC-047 étape 1] Compteur dédié « Préscolaire » du ménage.
 *
 * Additive, non destructive : recensements.instruction_prescolaire, entier non signé, défaut 0,
 * placé à côté des autres compteurs instruction_*.
 *
 * NULLABLE (comme les quatre compteurs voisins depuis 2026_12_14_000008, DEC-019) : le serveur
 * calcule les compteurs à partir des membres (DEC-042) et écrit NULL quand l'information est
 * inconnue (HouseholdCompositionService::computeCounters). Une colonne NOT NULL obligerait à
 * écrire 0 — une valeur inventée — pour une fiche dont l'instruction est inconnue.
 *
 * Reprise des lignes existantes (dans up()) :
 *  - instruction connue (les 4 compteurs voisins non NULL) → 0. C'est exact : avant ce compteur,
 *    un niveau « Préscolaire » n'était rattaché à aucun compteur, ce qui laissait les 4 compteurs
 *    à NULL (config/census.php : « jamais devinée ») ; une fiche dont ils sont tous connus ne
 *    contient donc aucun membre compté en préscolaire.
 *  - au moins un compteur voisin NULL (instruction inconnue) → NULL, pas 0.
 *
 * down() : refuse si une ligne contient une valeur > 0 (la supprimer perdrait une donnée réelle :
 * restaurer la sauvegarde préalable ou remettre les valeurs à 0 après accord). Sinon supprime la
 * colonne : seuls des 0 et des NULL disparaissent, et les deux se reconstituent à l'identique
 * par la reprise de up() (NULL ⇔ un compteur voisin NULL).
 */
return new class extends Migration
{
    private const SIBLINGS = ['instruction_aucun', 'instruction_primaire', 'instruction_secondaire', 'instruction_superieur'];

    public function up(): void
    {
        if (Schema::hasColumn('recensements', 'instruction_prescolaire')) {
            return;
        }

        Schema::table('recensements', function (Blueprint $table) {
            $table->unsignedInteger('instruction_prescolaire')->nullable()->default(0)->after('instruction_aucun');
        });

        DB::table('recensements')
            ->where(function ($query) {
                foreach (self::SIBLINGS as $column) {
                    $query->orWhereNull($column);
                }
            })
            ->update(['instruction_prescolaire' => null]);
    }

    public function down(): void
    {
        if (! Schema::hasColumn('recensements', 'instruction_prescolaire')) {
            return;
        }

        if (DB::table('recensements')->where('instruction_prescolaire', '>', 0)->exists()) {
            throw new RuntimeException(
                '[DB-005] Retour arrière refusé : recensements.instruction_prescolaire contient des comptes non nuls. '
                .'Supprimer la colonne les perdrait : restaurer la sauvegarde préalable.'
            );
        }

        Schema::table('recensements', fn (Blueprint $table) => $table->dropColumn('instruction_prescolaire'));
    }
};
