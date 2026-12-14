<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * [DB-005 / DEC-014] Membres du ménage stockés individuellement.
 * Le chef de ménage est un membre dont le lien est « Chef » ; il y en a au plus un par ménage.
 *
 * - id = uuid généré par le mobile pour chaque membre (clé d'idempotence du contrat /sync).
 * - Tous les champs descriptifs sont nullables (DEC-019 : une donnée manquante reste vide).
 * - Colonnes de suivi de sync (DB-004) : version, client_updated_at, device_id, synced_at.
 * - recensement_id : ON DELETE RESTRICT (même politique que DB-003 : la suppression physique
 *   d'un ménage ne doit pas effacer en silence des données collectées).
 *
 * Unicité « un seul Chef par ménage » GARANTIE PAR LA BASE, de façon portable
 * (MySQL/MariaDB n'ont pas d'index unique partiel) : colonne générée STOCKÉE
 * est_chef_actif = 1 si le membre est un chef actif (LOWER(TRIM(lien)) = 'chef' et non
 * supprimé logiquement), NULL sinon, et index unique (recensement_id, est_chef_actif).
 * Les NULL étant distincts dans un index unique (SQLite, MySQL, MariaDB), seuls les chefs
 * actifs entrent en concurrence. Un deuxième chef actif → violation d'unicité (QueryException).
 * L'expression ne lit que des colonnes VARCHAR/TIMESTAMP : MariaDB refuse (erreur 1901) une
 * expression générée qui renvoie une colonne CHAR, dépendante du sql_mode PAD_CHAR_TO_FULL_LENGTH.
 *
 * down() : refuse de supprimer la table si elle contient des lignes (perte de données
 * collectées) ; retour arrière dans ce cas = restauration de la sauvegarde préalable.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('membres_menage')) {
            return;
        }

        Schema::create('membres_menage', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('recensement_id')->constrained('recensements')->restrictOnDelete();
            $table->unsignedSmallInteger('ordre')->nullable();

            $table->string('nom', 100)->nullable();
            $table->string('prenom', 100)->nullable();
            $table->string('sexe', 10)->nullable();
            $table->unsignedSmallInteger('age')->nullable();
            $table->date('date_naissance')->nullable();
            $table->string('lien', 50)->nullable();
            $table->string('niveau_scolaire', 100)->nullable();
            $table->string('profession', 255)->nullable();
            $table->string('situation_matrimoniale', 50)->nullable();
            $table->string('telephone', 50)->nullable();
            $table->boolean('est_handicape')->nullable();

            // DB-004 : suivi de synchronisation
            $table->unsignedInteger('version')->default(1);
            $table->timestamp('client_updated_at')->nullable();
            $table->string('device_id', 100)->nullable();
            $table->timestamp('synced_at')->nullable();

            $table->softDeletes();
            $table->timestamps();

            // DEC-014 : un seul chef actif par ménage (voir en-tête).
            $table->unsignedTinyInteger('est_chef_actif')->nullable()
                ->storedAs("CASE WHEN LOWER(TRIM(lien)) = 'chef' AND deleted_at IS NULL THEN 1 ELSE NULL END");

            $table->index('recensement_id');
            $table->unique(['recensement_id', 'est_chef_actif'], 'membres_menage_un_chef_par_menage_unique');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('membres_menage')) {
            return;
        }
        $rows = DB::table('membres_menage')->count();
        if ($rows > 0) {
            throw new RuntimeException(
                "[DB-005] Retour arrière refusé : membres_menage contient {$rows} ligne(s) collectée(s). "
                .'Les supprimer ferait perdre des données terrain : restaurer la sauvegarde préalable '
                .'ou exporter puis vider la table avec accord humain.'
            );
        }
        Schema::drop('membres_menage');
    }
};
