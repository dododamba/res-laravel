<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * [BE-001 volet schéma / DEC-019] Fiche terrain incomplète acceptée : un champ manquant reste
 * vide (NULL) et la fiche est marquée « incomplète » ; plus aucune valeur inventée.
 *
 * 1. Colonnes NOT NULL que la sync remplissait de valeurs inventées → rendues NULLABLES
 *    (modification non destructive ; le défaut 0 est CONSERVÉ pour ne pas changer le
 *    comportement des saisies back-office qui omettent ces champs : pour « inconnu », la
 *    sync doit écrire NULL explicitement) :
 *    - recensements : nombre_personnes, nombre_hommes, nombre_femmes, nombre_enfants,
 *      nombre_jeunes, nombre_handicapes, instruction_aucun, instruction_primaire,
 *      instruction_secondaire, instruction_superieur
 *    - operateurs : effectif_hommes, effectif_femmes, effectif_total, effectif_permanents,
 *      effectif_temporaires
 *    Les autres colonnes concernées par les valeurs inventées (chef_*, adresse, numero_porte,
 *    nom_commercial, promoteur_*, categorie_id, secteur_id, quartier_id, carre_id, maisons.*)
 *    sont DÉJÀ nullables depuis leur création.
 * 2. Indicateur « incomplète » sur recensements, maisons, operateurs :
 *    - est_incomplet (booléen, défaut false, indexé pour la liste « à compléter »)
 *    - champs_manquants (JSON, liste des champs absents, nullable)
 *
 * down() : refuse si une colonne rendue nullable contient un NULL ou si une fiche est marquée
 * incomplète (revenir en arrière imposerait d'inventer des valeurs ou de perdre l'information) ;
 * sinon rétablit NOT NULL DEFAULT 0 et supprime les deux colonnes d'indicateur.
 */
return new class extends Migration
{
    private array $nullable = [
        'recensements' => ['nombre_personnes', 'nombre_hommes', 'nombre_femmes', 'nombre_enfants', 'nombre_jeunes',
            'nombre_handicapes', 'instruction_aucun', 'instruction_primaire', 'instruction_secondaire', 'instruction_superieur'],
        'operateurs' => ['effectif_hommes', 'effectif_femmes', 'effectif_total', 'effectif_permanents', 'effectif_temporaires'],
    ];

    private array $flagged = ['recensements', 'maisons', 'operateurs'];

    public function up(): void
    {
        foreach ($this->nullable as $name => $columns) {
            Schema::table($name, function (Blueprint $table) use ($columns) {
                foreach ($columns as $column) {
                    $table->integer($column)->nullable()->default(0)->change();
                }
            });
        }

        foreach ($this->flagged as $name) {
            if (Schema::hasColumn($name, 'est_incomplet')) {
                continue;
            }
            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->boolean('est_incomplet')->default(false);
                $table->json('champs_manquants')->nullable();
                $table->index('est_incomplet', $name.'_est_incomplet_index');
            });
        }
    }

    public function down(): void
    {
        foreach ($this->nullable as $name => $columns) {
            foreach ($columns as $column) {
                if (DB::table($name)->whereNull($column)->exists()) {
                    throw new RuntimeException(
                        "[DEC-019] Retour arrière refusé : {$name}.{$column} contient des valeurs inconnues (NULL). "
                        .'Rétablir NOT NULL imposerait d\'inventer une valeur : restaurer la sauvegarde préalable.'
                    );
                }
            }
        }
        foreach ($this->flagged as $name) {
            if (Schema::hasColumn($name, 'est_incomplet')
                && DB::table($name)->where('est_incomplet', true)->orWhereNotNull('champs_manquants')->exists()) {
                throw new RuntimeException(
                    "[DEC-019] Retour arrière refusé : des fiches de {$name} sont marquées incomplètes. "
                    .'Restaurer la sauvegarde préalable.'
                );
            }
        }

        foreach ($this->flagged as $name) {
            if (! Schema::hasColumn($name, 'est_incomplet')) {
                continue;
            }
            Schema::table($name, fn (Blueprint $table) => $table->dropIndex($name.'_est_incomplet_index'));
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn(['est_incomplet', 'champs_manquants']));
        }

        foreach ($this->nullable as $name => $columns) {
            Schema::table($name, function (Blueprint $table) use ($columns) {
                foreach ($columns as $column) {
                    $table->integer($column)->nullable(false)->default(0)->change();
                }
            });
        }
    }
};
