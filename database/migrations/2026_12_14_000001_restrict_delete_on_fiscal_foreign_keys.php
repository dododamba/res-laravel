<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * [DB-002] Données financières : remplace les ON DELETE CASCADE par ON DELETE RESTRICT.
 *
 * Avant : supprimer physiquement un opérateur ou une taxe effaçait en cascade
 * les affectations de taxe, paiements, exonérations, relances et l'historique.
 * Après : la suppression physique d'un parent ayant des enregistrements
 * financiers est refusée par la base (aucune ligne n'est touchée).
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
        ['taxe_operateurs', 'operateur_id', 'operateurs'],
        ['taxe_operateurs', 'taxe_id', 'taxes'],
        ['paiement_taxes', 'taxe_operateur_id', 'taxe_operateurs'],
        ['exonerations', 'taxe_operateur_id', 'taxe_operateurs'],
        ['recouvrements', 'taxe_operateur_id', 'taxe_operateurs'],
        ['historique_paiements', 'taxe_operateur_id', 'taxe_operateurs'],
        ['historique_paiements', 'paiement_id', 'paiement_taxes'],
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
