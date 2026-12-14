<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * [DB-003] Référentiels RH et pistes d'audit : remplace les ON DELETE CASCADE
 * par ON DELETE RESTRICT.
 *
 * Avant : supprimer physiquement une fonction (paramètre) supprimait tous les
 * agents de cette fonction, leurs affectations et les équipes qu'ils dirigent ;
 * supprimer une fiche (ménage, habitat, opérateur) effaçait son historique.
 * Après : la base refuse ces suppressions tant que des lignes dépendantes existent.
 * Toutes les colonnes concernées sont NOT NULL : SET NULL est impossible, d'où RESTRICT.
 *
 * Volontairement INCHANGÉES (cascade conservée) : tables pivot de liaison
 * (equipe_agent, recensement_besoin_prioritaire, user_roles, role_permissions,
 * user_permissions) : elles ne portent ni historique ni donnée métier propre.
 *
 * Non destructive : seules les CONTRAINTES sont supprimées puis recréées ;
 * aucune colonne, aucune table, aucune ligne n'est modifiée.
 * MySQL/MariaDB : ALTER TABLE DROP FOREIGN KEY puis ADD CONSTRAINT.
 * SQLite : reconstruction de table gérée par Laravel (PRAGMA foreign_keys
 * désactivé pendant l'opération).
 * down() rétablit exactement ON DELETE CASCADE.
 */
return new class extends Migration
{
    /**
     * Précaution : hors transaction, pour que le PRAGMA foreign_keys = OFF émis
     * par Laravel pendant la reconstruction SQLite soit effectif (SQLite l'ignore
     * dans une transaction). Le test de cycle passe aussi en mode transactionnel ;
     * la précaution est conservée. Sans effet sous MySQL (DDL non transactionnel).
     */
    public $withinTransaction = false;

    /** [table, colonne, table référencée] */
    private array $foreignKeys = [
        ['agents', 'personne_id', 'personnes'],
        ['agents', 'fonction_id', 'fonctions'],
        ['equipes', 'chef_id', 'agents'],
        ['equipes', 'campagne_id', 'campagnes'],
        ['affectations', 'agent_id', 'agents'],
        ['affectations', 'fonction_id', 'fonctions'],
        ['historique_recensements', 'recensement_id', 'recensements'],
        ['historique_maisons', 'maison_id', 'maisons'],
        ['historique_operateurs', 'operateur_id', 'operateurs'],
    ];

    public function up(): void
    {
        foreach ($this->foreignKeys as [$table, $column, $references]) {
            $this->setOnDelete($table, $column, $references, 'restrict');
        }
    }

    public function down(): void
    {
        foreach (array_reverse($this->foreignKeys) as [$table, $column, $references]) {
            $this->setOnDelete($table, $column, $references, 'cascade');
        }
    }

    /**
     * Supprime puis recrée la contrainte de clé étrangère avec l'action demandée.
     * Idempotent : ne fait rien si la contrainte a déjà l'action attendue.
     */
    private function setOnDelete(string $table, string $column, string $references, string $action): void
    {
        $existing = collect(Schema::getForeignKeys($table))
            ->first(fn (array $fk) => $fk['columns'] === [$column]);

        if ($existing && strtolower((string) $existing['on_delete']) === $action) {
            return;
        }

        $isSqlite = Schema::getConnection()->getDriverName() === 'sqlite';

        Schema::table($table, function (Blueprint $blueprint) use ($existing, $column, $references, $action, $isSqlite) {
            if ($existing) {
                // SQLite : contraintes sans nom, suppression par colonne.
                // MySQL/MariaDB : nom réel lu dans le schéma (convention Laravel attendue).
                if ($isSqlite || empty($existing['name'])) {
                    $blueprint->dropForeign([$column]);
                } else {
                    $blueprint->dropForeign($existing['name']);
                }
            }

            $blueprint->foreign($column)->references('id')->on($references)->onDelete($action);
        });
    }
};
