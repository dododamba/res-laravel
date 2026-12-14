<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * [DB-009] Index pour les filtres, la recherche, la pagination et le pull de sync.
 *
 * Purement additive : création d'index uniquement, aucune donnée modifiée.
 * Idempotente : un index déjà présent (même nom) n'est pas recréé.
 * down() supprime uniquement les index créés par cette migration (sous MySQL/MariaDB,
 * après avoir recréé l'index simple d'une FK qui ne serait plus servie : DB-022).
 *
 * Production (MySQL/MariaDB InnoDB) : CREATE INDEX est en ligne (ALGORITHM=INPLACE,
 * écritures autorisées) mais sa durée dépend du volume réel : NON MESURÉE ici.
 * Longueurs d'index : la plus longue (audit_logs object_class 255 + object_id 255)
 * fait 2040 octets en utf8mb4, sous la limite InnoDB de 3072 octets (format DYNAMIC).
 */
return new class extends Migration
{
    /** table => liste d'index (chaque index = liste de colonnes) */
    private array $indexes = [
        // Listes et tableaux de bord : filtre par statut sur les lignes non supprimées.
        // Sync pull : SyncApiController::pull filtre updated_at >= lastSync.
        'recensements' => [['statut', 'deleted_at'], ['updated_at']],
        'maisons' => [['statut', 'deleted_at'], ['updated_at']],
        'operateurs' => [['statut', 'deleted_at'], ['updated_at'], ['nom_commercial']],
        // Fiscalité : tableaux de bord par année fiscale et statut ; échéances.
        'taxe_operateurs' => [['statut', 'deleted_at'], ['annee_fiscale', 'statut'], ['date_limite']],
        'paiement_taxes' => [['statut', 'deleted_at'], ['date_paiement']],
        // Journal d'audit : consultation par objet et par date.
        'audit_logs' => [['object_class', 'object_id'], ['created_at']],
        // AgentScopeService : affectations actives d'un agent, lues à chaque requête.
        'affectations' => [['agent_id', 'statut']],
    ];

    public function up(): void
    {
        foreach ($this->indexes as $table => $indexes) {
            foreach ($indexes as $columns) {
                $name = $this->indexName($table, $columns);
                if (Schema::hasIndex($table, $name)) {
                    continue;
                }
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($columns, $name));
            }
        }
    }

    public function down(): void
    {
        foreach (array_reverse($this->indexes, true) as $table => $indexes) {
            foreach ($indexes as $columns) {
                $name = $this->indexName($table, $columns);
                if (! Schema::hasIndex($table, $name)) {
                    continue;
                }
                $this->keepForeignKeysIndexed($table, $name);
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($name));
            }
        }
    }

    /**
     * [DB-022] MySQL/MariaDB (InnoDB) exige qu'une clé étrangère soit servie par un index dont
     * elle forme le préfixe. Quand up() a créé affectations(agent_id, statut), InnoDB a supprimé
     * silencieusement l'index implicite de la FK affectations.agent_id et s'appuie sur le
     * composite : le supprimer directement échoue (erreur 1553). Avant de supprimer un index,
     * on recrée donc, pour chaque FK qu'il est le seul à servir, un index simple portant le nom
     * de la contrainte (nom de l'index implicite d'origine). Aucune donnée touchée.
     * SQLite n'impose pas d'index aux clés étrangères : rien à faire.
     */
    private function keepForeignKeysIndexed(string $table, string $dropping): void
    {
        if (! in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $indexes = Schema::getIndexes($table);
        $droppingColumns = null;
        foreach ($indexes as $index) {
            if ($index['name'] === $dropping) {
                $droppingColumns = $index['columns'];
            }
        }
        if ($droppingColumns === null) {
            return;
        }

        $isPrefix = fn (array $fkColumns, array $indexColumns) => array_slice($indexColumns, 0, count($fkColumns)) === $fkColumns;

        foreach (Schema::getForeignKeys($table) as $fk) {
            if (! $isPrefix($fk['columns'], $droppingColumns)) {
                continue;
            }
            $servedElsewhere = false;
            foreach ($indexes as $index) {
                if ($index['name'] !== $dropping && $isPrefix($fk['columns'], $index['columns'])) {
                    $servedElsewhere = true;
                }
            }
            if (! $servedElsewhere) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($fk['columns'], $fk['name']));
            }
        }
    }

    /** Nom conventionnel Laravel : <table>_<col1>_<col2>_index (≤ 64 caractères). */
    private function indexName(string $table, array $columns): string
    {
        return strtolower($table.'_'.implode('_', $columns).'_index');
    }
};
