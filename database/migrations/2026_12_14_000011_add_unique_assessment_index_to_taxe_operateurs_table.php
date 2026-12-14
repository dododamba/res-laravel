<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * [DB-023] Une seule créance par (opérateur, taxe, exercice fiscal).
 *
 * Additive, non destructive : création d'un index UNIQUE sur
 * taxe_operateurs(operateur_id, taxe_id, annee_fiscale). Aucune ligne n'est modifiée.
 *
 * Doublons préexistants : avant de créer l'index, up() compte les groupes
 * (operateur_id, taxe_id, annee_fiscale) ayant plus d'une ligne, lignes supprimées
 * logiquement (deleted_at non NULL) COMPRISES. S'il y en a, la migration échoue avec un
 * message donnant le nombre de groupes : aucune suppression ni fusion automatique. Les
 * doublons sont à examiner par un humain (requête de diagnostic dans
 * PROJECT_STABILIZATION/reports/02_database.md, lot DB-023).
 *
 * Suppression logique (SoftDeletes sur TaxeOperateur) : l'index porte aussi sur les lignes
 * supprimées logiquement. Une créance supprimée logiquement empêche donc d'en recréer une
 * pour le même (opérateur, taxe, exercice) : c'est le comportement actuel voulu
 * (AnnualTaxAssessmentService : « une créance supprimée n'est pas recréée »), à confirmer
 * par DEC-051 b. Si la décision change (recréation autorisée), une migration additive
 * ultérieure remplacera cet index par un index « une seule créance ACTIVE » (colonne
 * générée), sans toucher aux données.
 *
 * down() supprime uniquement cet index. Sous MySQL/MariaDB (InnoDB), la clé étrangère
 * operateur_id peut s'appuyer sur cet index (préfixe gauche) après que InnoDB a supprimé
 * silencieusement son index implicite : supprimer l'index directement échouerait (erreur
 * 1553, cf. DB-022). down() recrée donc d'abord, pour chaque FK que cet index est le seul à
 * servir, un index simple portant le nom de la contrainte. Aucune donnée touchée.
 *
 * Production (InnoDB) : ADD UNIQUE INDEX est en ligne (ALGORITHM=INPLACE, écritures
 * autorisées) ; durée proportionnelle au volume de taxe_operateurs : NON MESURÉE.
 */
return new class extends Migration
{
    private const TABLE = 'taxe_operateurs';

    private const COLUMNS = ['operateur_id', 'taxe_id', 'annee_fiscale'];

    private const INDEX = 'taxe_operateurs_operateur_id_taxe_id_annee_fiscale_unique';

    public function up(): void
    {
        if (Schema::hasIndex(self::TABLE, self::INDEX)) {
            return;
        }

        $this->refuseIfDuplicates();

        Schema::table(self::TABLE, fn (Blueprint $table) => $table->unique(self::COLUMNS, self::INDEX));
    }

    public function down(): void
    {
        if (! Schema::hasIndex(self::TABLE, self::INDEX)) {
            return;
        }

        $this->keepForeignKeysIndexed();

        Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropUnique(self::INDEX));
    }

    /**
     * Lecture seule. Échoue si un (opérateur, taxe, exercice) porte plus d'une ligne,
     * lignes supprimées logiquement comprises (l'index unique les couvre aussi).
     */
    private function refuseIfDuplicates(): void
    {
        $groups = DB::table(self::TABLE)
            ->select(self::COLUMNS)
            ->selectRaw('COUNT(*) AS lignes')
            ->selectRaw('SUM(CASE WHEN deleted_at IS NULL THEN 1 ELSE 0 END) AS actives')
            ->groupBy(self::COLUMNS)
            ->havingRaw('COUNT(*) > 1')
            ->get();

        if ($groups->isEmpty()) {
            return;
        }

        $activeDuplicates = $groups->filter(fn ($g) => (int) $g->actives > 1)->count();

        throw new RuntimeException(sprintf(
            '[DB-023] Migration refusée : %d groupe(s) (operateur_id, taxe_id, annee_fiscale) portent plusieurs '
            .'créances dans taxe_operateurs (%d ligne(s) au total ; %d groupe(s) avec plusieurs créances actives, '
            .'%d groupe(s) impliquant une créance supprimée logiquement). Aucune donnée n\'a été modifiée. '
            .'Examiner ces groupes avec la requête de diagnostic DB-023 (rapport a02), les régulariser après '
            .'décision humaine, puis relancer la migration.',
            $groups->count(),
            $groups->sum(fn ($g) => (int) $g->lignes),
            $activeDuplicates,
            $groups->count() - $activeDuplicates,
        ));
    }

    /**
     * [DB-022] MySQL/MariaDB : avant de supprimer l'index, garantir que chaque clé étrangère
     * dont il est le seul index « préfixe » reste servie par un index simple (nom de la
     * contrainte, comme l'index implicite d'origine). SQLite : rien à faire.
     */
    private function keepForeignKeysIndexed(): void
    {
        if (! in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $isPrefix = fn (array $fkColumns, array $indexColumns) => array_slice($indexColumns, 0, count($fkColumns)) === $fkColumns;
        $indexes = Schema::getIndexes(self::TABLE);

        foreach (Schema::getForeignKeys(self::TABLE) as $fk) {
            if (! $isPrefix($fk['columns'], self::COLUMNS)) {
                continue;
            }
            $servedElsewhere = false;
            foreach ($indexes as $index) {
                if ($index['name'] !== self::INDEX && $isPrefix($fk['columns'], $index['columns'])) {
                    $servedElsewhere = true;
                }
            }
            if (! $servedElsewhere) {
                Schema::table(self::TABLE, fn (Blueprint $table) => $table->index($fk['columns'], $fk['name']));
            }
        }
    }
};
