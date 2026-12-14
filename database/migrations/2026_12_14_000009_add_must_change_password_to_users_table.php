<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * [DB-021] Changement de mot de passe forcé à la prochaine connexion (complète SEC-012 :
 * comptes agents créés avec un mot de passe initial généré).
 *
 * Additive : booléen NOT NULL défaut false → aucun compte existant n'est forcé.
 * La pose (création de compte, réinitialisation) et le contrôle à la connexion sont du
 * ressort d'a01/a03 (et a04 pour l'écran mobile). Colonne volontairement non assignable
 * en masse dans User : la poser explicitement ($user->must_change_password = true).
 *
 * down() supprime la colonne (perte du seul drapeau : les comptes concernés ne seraient
 * plus forcés à changer leur mot de passe — à signaler avant tout retour arrière).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'must_change_password')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('must_change_password')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'must_change_password')) {
            Schema::table('users', fn (Blueprint $table) => $table->dropColumn('must_change_password'));
        }
    }
};
