<?php

namespace Tests\Feature\Database\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Jeu minimal de lignes TEST_ (agent, ménage, habitat, opérateur, historiques) inséré
 * directement en SQL sur une connexion de test, pour vérifier qu'un cycle de migration
 * conserve les données existantes.
 */
trait SeedsTestSurveyRows
{
    /** Tables comptées avant/après un cycle de migration. */
    protected array $surveyTables = ['agents', 'recensements', 'maisons', 'operateurs',
        'historique_recensements', 'historique_maisons', 'historique_operateurs', 'users'];

    /** @return array<string,string> identifiants créés */
    protected function seedTestSurveyRows(string $connection): array
    {
        $db = DB::connection($connection);
        $ts = ['created_at' => now(), 'updated_at' => now()];
        $uuid = fn () => (string) Str::uuid();
        $ids = ['personne' => $uuid(), 'fonction' => $uuid(), 'agent' => $uuid(), 'user' => $uuid(),
            'recensement' => $uuid(), 'maison' => $uuid(), 'operateur' => $uuid()];

        $db->table('users')->insert(['id' => $ids['user'], 'uuid' => $ids['user'], 'email' => 'test_'.Str::random(6).'@example.test', 'password' => 'x'] + $ts);
        $db->table('personnes')->insert(['id' => $ids['personne'], 'prenom' => 'TEST_Prenom', 'nom' => 'TEST_Nom', 'email' => 'test_'.Str::random(6).'@example.test'] + $ts);
        $db->table('fonctions')->insert(['id' => $ids['fonction'], 'uuid' => $ids['fonction'], 'nom' => 'TEST_Fonction', 'slug' => 'test-fonction-'.Str::random(6)] + $ts);
        $db->table('agents')->insert(['id' => $ids['agent'], 'personne_id' => $ids['personne'], 'fonction_id' => $ids['fonction'], 'matricule' => 'TEST_'.Str::random(6)] + $ts);
        $db->table('recensements')->insert(['id' => $ids['recensement'], 'uuid' => $ids['recensement'], 'chef_nom' => 'TEST_Chef',
            'nombre_hommes' => 2, 'nombre_femmes' => 3, 'nombre_personnes' => 5, 'statut' => 'valide'] + $ts);
        $db->table('maisons')->insert(['id' => $ids['maison'], 'adresse' => 'TEST_Adresse'] + $ts);
        $db->table('operateurs')->insert(['id' => $ids['operateur'], 'uuid' => $ids['operateur'], 'nom_commercial' => 'TEST_Operateur', 'effectif_total' => 4] + $ts);
        $db->table('historique_recensements')->insert(['id' => $uuid(), 'recensement_id' => $ids['recensement'], 'action' => 'TEST_creation'] + $ts);
        $db->table('historique_maisons')->insert(['id' => $uuid(), 'maison_id' => $ids['maison'], 'action' => 'TEST_creation'] + $ts);
        $db->table('historique_operateurs')->insert(['id' => $uuid(), 'operateur_id' => $ids['operateur'], 'action' => 'TEST_creation'] + $ts);

        return $ids;
    }

    /** @return array<string,int> */
    protected function surveyCounts(string $connection, array $extra = []): array
    {
        $counts = [];
        foreach (array_merge($this->surveyTables, $extra) as $table) {
            $counts[$table] = DB::connection($connection)->table($table)->count();
        }

        return $counts;
    }
}
