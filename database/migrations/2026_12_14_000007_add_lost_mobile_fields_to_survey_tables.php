<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * [DB-005] Champs saisis sur le mobile qui n'avaient pas de colonne et étaient soit
 * ignorés, soit concaténés en texte libre (observations / adresse_descriptive).
 * Toutes les colonnes sont nullables : aucune ligne existante modifiée.
 *
 * - recensements.besoins_autres          : besoins prioritaires « autres » (texte libre, mobile besoinsAutres)
 * - maisons.titre_foncier                : référence du titre foncier (mobile titreFoncier)
 * - maisons.permis_construire            : référence du permis de construire (mobile permisConstruire)
 * - operateurs.situation_fiscale         : situation fiscale déclarée (mobile situationFiscale)
 * - operateurs.statut_local              : statut du local (mobile statutLocal)
 * - operateurs.date_creation_activite    : date de création de l'activité (mobile dateCreation)
 * Situation matrimoniale et profession du chef : portées par le membre « Chef » (membres_menage).
 *
 * down() refuse de supprimer une colonne qui contient des valeurs (perte de données terrain).
 */
return new class extends Migration
{
    /** table => [colonne => définition] */
    private function columns(): array
    {
        return [
            'recensements' => ['besoins_autres' => fn (Blueprint $t) => $t->text('besoins_autres')->nullable()],
            'maisons' => [
                'titre_foncier' => fn (Blueprint $t) => $t->string('titre_foncier', 100)->nullable(),
                'permis_construire' => fn (Blueprint $t) => $t->string('permis_construire', 100)->nullable(),
            ],
            'operateurs' => [
                'situation_fiscale' => fn (Blueprint $t) => $t->string('situation_fiscale', 100)->nullable(),
                'statut_local' => fn (Blueprint $t) => $t->string('statut_local', 100)->nullable(),
                'date_creation_activite' => fn (Blueprint $t) => $t->date('date_creation_activite')->nullable(),
            ],
        ];
    }

    public function up(): void
    {
        foreach ($this->columns() as $name => $columns) {
            Schema::table($name, function (Blueprint $table) use ($name, $columns) {
                foreach ($columns as $column => $define) {
                    if (! Schema::hasColumn($name, $column)) {
                        $define($table);
                    }
                }
            });
        }
    }

    public function down(): void
    {
        $existing = [];
        foreach ($this->columns() as $name => $columns) {
            foreach (array_keys($columns) as $column) {
                if (! Schema::hasColumn($name, $column)) {
                    continue;
                }
                if (DB::table($name)->whereNotNull($column)->exists()) {
                    throw new RuntimeException(
                        "[DB-005] Retour arrière refusé : {$name}.{$column} contient des données terrain. "
                        .'Restaurer la sauvegarde préalable ou exporter ces valeurs avec accord humain.'
                    );
                }
                $existing[$name][] = $column;
            }
        }
        foreach ($existing as $name => $columns) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn($columns));
        }
    }
};
