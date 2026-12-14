<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * [DB-004 / DEC-010] Historisation d'une resoumission terrain : quand une fiche déjà
 * validée/rejetée est renvoyée par le terrain, elle repart en « soumis » et l'état de
 * validation précédent est conservé dans l'historique (pas d'écrasement silencieux).
 *
 * Colonnes ajoutées aux trois tables historique_* (toutes nullables, lignes existantes inchangées) :
 * - statut_precedent / statut_nouveau : transition de statut enregistrée.
 * - source : origine de l'événement (ex. « resoumission_terrain », « back_office », « sync »).
 * - validateur_precedent_id : agent qui avait validé/rejeté la version remplacée (FK agents, SET NULL).
 * - date_validation_precedente : date de cette validation/rejet.
 * Le contenu de la version remplacée peut être conservé dans la colonne JSON existante `details`.
 *
 * down() supprime uniquement ces colonnes (et la FK ajoutée).
 */
return new class extends Migration
{
    private array $tables = ['historique_recensements', 'historique_maisons', 'historique_operateurs'];

    public function up(): void
    {
        foreach ($this->tables as $name) {
            if (Schema::hasColumn($name, 'source')) {
                continue;
            }
            Schema::table($name, function (Blueprint $table) {
                $table->string('statut_precedent', 50)->nullable();
                $table->string('statut_nouveau', 50)->nullable();
                $table->string('source', 50)->nullable();
                $table->foreignUuid('validateur_precedent_id')->nullable()->constrained('agents')->nullOnDelete();
                $table->timestamp('date_validation_precedente')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach ($this->tables as $name) {
            if (! Schema::hasColumn($name, 'source')) {
                continue;
            }
            Schema::table($name, function (Blueprint $table) {
                $table->dropForeign(['validateur_precedent_id']);
            });
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn(['statut_precedent', 'statut_nouveau', 'source', 'validateur_precedent_id', 'date_validation_precedente']);
            });
        }
    }
};
