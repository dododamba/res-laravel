<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * [FORM-001] Habitat saisi sans carré : le quartier doit être enregistré sur la fiche.
 *
 * `maisons` ne connaissait son quartier que par son carré. Le carré devenant facultatif, une fiche sans carré
 * aurait perdu tout rattachement (invisible pour l'agent, absente des statistiques du quartier).
 *
 * Additive : une colonne NULLABLE et son index ; aucune ligne existante n'est modifiée. Les fiches antérieures
 * gardent NULL et leur quartier reste déduit de leur carré.
 * down() refuse si une fiche n'a que ce quartier pour localisation (elle la perdrait).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('maisons', 'quartier_id')) {
            return;
        }
        Schema::table('maisons', function (Blueprint $table) {
            $table->foreignUuid('quartier_id')->nullable()->constrained('quartiers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('maisons', 'quartier_id')) {
            return;
        }
        $rows = DB::table('maisons')->whereNotNull('quartier_id')->whereNull('carre_id')->count();
        if ($rows > 0) {
            throw new RuntimeException("[FORM-001] Retour arrière refusé : {$rows} habitation(s) sans carré perdraient leur quartier. Restaurer la sauvegarde préalable.");
        }
        Schema::table('maisons', fn (Blueprint $table) => $table->dropConstrainedForeignId('quartier_id'));
    }
};
