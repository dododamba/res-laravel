<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * [DB-004] Colonnes de suivi de synchronisation pour le contrat /sync gelé
 * (idempotence par uuid, détection de conflits/versions, DEC-010).
 *
 * Purement additive : nouvelles colonnes nullables ou avec défaut, aucune donnée modifiée.
 * Les lignes existantes reçoivent version = 1 et NULL ailleurs.
 *
 * - version            : compteur de version serveur, +1 à chaque modification acceptée (a05/a01).
 * - client_updated_at  : horodatage de dernière modification sur le téléphone (envoyé par le mobile).
 * - device_id          : identifiant de l'appareil ayant poussé la dernière version.
 * - synced_at          : date de la dernière synchronisation acceptée par le serveur.
 * - sync_hash          : empreinte (ex. SHA-256 hex) du contenu métier reçu au dernier push accepté,
 *                        pour reconnaître un rejeu idempotent (contrat §3.6 règle 6).
 *
 * down() supprime uniquement ces colonnes (perte des seules valeurs de suivi de sync).
 */
return new class extends Migration
{
    private array $tables = ['recensements', 'maisons', 'operateurs'];

    public function up(): void
    {
        foreach ($this->tables as $name) {
            Schema::table($name, function (Blueprint $table) use ($name) {
                if (! Schema::hasColumn($name, 'version')) {
                    $table->unsignedInteger('version')->default(1);
                }
                if (! Schema::hasColumn($name, 'client_updated_at')) {
                    $table->timestamp('client_updated_at')->nullable();
                }
                if (! Schema::hasColumn($name, 'device_id')) {
                    $table->string('device_id', 100)->nullable();
                }
                if (! Schema::hasColumn($name, 'synced_at')) {
                    $table->timestamp('synced_at')->nullable();
                }
                if (! Schema::hasColumn($name, 'sync_hash')) {
                    $table->string('sync_hash', 64)->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        foreach ($this->tables as $name) {
            $columns = array_values(array_filter(
                ['version', 'client_updated_at', 'device_id', 'synced_at', 'sync_hash'],
                fn (string $column) => Schema::hasColumn($name, $column)
            ));
            if ($columns !== []) {
                Schema::table($name, fn (Blueprint $table) => $table->dropColumn($columns));
            }
        }
    }
};
