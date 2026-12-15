<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * [AFF-001] Gestion des affectations : auteur, filiation des transferts, journal des changements,
 * et référence de l'affectation utilisée au moment de la collecte.
 *
 * Additive : aucune colonne modifiée ni supprimée, aucune ligne existante modifiée. Les fiches et
 * affectations antérieures gardent des valeurs NULL (inconnues), jamais reconstituées.
 * down() refuse si le journal contient des lignes : l'historique ne se supprime pas.
 */
return new class extends Migration
{
    private const COLLECTED = ['recensements', 'maisons', 'operateurs'];

    public function up(): void
    {
        if (! Schema::hasColumn('affectations', 'assigned_by')) {
            Schema::table('affectations', function (Blueprint $table) {
                $table->foreignUuid('assigned_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignUuid('affectation_precedente_id')->nullable()->constrained('affectations')->restrictOnDelete();
                $table->index(['quartier_id', 'statut'], 'affectations_quartier_id_statut_index');
            });
        }

        if (! Schema::hasTable('affectation_historiques')) {
            Schema::create('affectation_historiques', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->foreignUuid('affectation_id')->constrained('affectations')->restrictOnDelete();
                $table->string('action', 30);
                $table->string('ancien_statut', 50)->nullable();
                $table->string('nouveau_statut', 50)->nullable();
                $table->json('avant')->nullable();
                $table->json('apres')->nullable();
                $table->string('motif', 255)->nullable();
                $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('user_nom', 255)->nullable();
                $table->timestamp('created_at')->nullable();
                $table->index(['affectation_id', 'created_at'], 'affectation_historiques_aff_date_index');
            });
        }

        foreach (self::COLLECTED as $name) {
            if (! Schema::hasColumn($name, 'affectation_id')) {
                Schema::table($name, function (Blueprint $table) {
                    $table->foreignUuid('affectation_id')->nullable()->constrained('affectations')->restrictOnDelete();
                });
            }
        }
    }

    public function down(): void
    {
        $rows = Schema::hasTable('affectation_historiques') ? DB::table('affectation_historiques')->count() : 0;
        if ($rows > 0) {
            throw new RuntimeException("[AFF-001] Retour arrière refusé : {$rows} ligne(s) d'historique d'affectation seraient perdues. Restaurer la sauvegarde préalable.");
        }

        foreach (self::COLLECTED as $name) {
            if (Schema::hasColumn($name, 'affectation_id')) {
                Schema::table($name, fn (Blueprint $table) => $table->dropConstrainedForeignId('affectation_id'));
            }
        }
        Schema::dropIfExists('affectation_historiques');
        if (Schema::hasColumn('affectations', 'assigned_by')) {
            // MySQL : la clé étrangère quartier_id doit rester servie par un index simple (cf. DB-022).
            Schema::table('affectations', fn (Blueprint $table) => $table->index('quartier_id', 'affectations_quartier_id_foreign'));
            Schema::table('affectations', function (Blueprint $table) {
                $table->dropIndex('affectations_quartier_id_statut_index');
                $table->dropConstrainedForeignId('affectation_precedente_id');
                $table->dropConstrainedForeignId('assigned_by');
            });
        }
    }
};
