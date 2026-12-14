<?php

/*
|--------------------------------------------------------------------------
| Paramètres métier du recensement (point unique de configuration)
|--------------------------------------------------------------------------
|
| DEC-042 : les compteurs du ménage (nombre_*, instruction_*) sont calculés par le serveur
| à partir des membres (table membres_menage, DEC-014) ; toute valeur de compteur envoyée par le
| client est ignorée.
|
| Décisions humaines appliquées (PROJECT_STABILIZATION/DECISION_LOG.md) :
|   DEC-015 : enfant = 0-14 ans révolus ; jeune = 15-35 ans inclus ; total = nombre de membres.
|   DEC-045 : (a) le chef de ménage compte parmi les jeunes s'il est dans la tranche, jamais parmi
|             les enfants ; (b) instruction comptée sur tous les membres ; (c) « Préscolaire »
|             alimente le compteur dédié instruction_prescolaire ; (d) nombre_handicapes = somme des
|             membres marqués handicapés.
| Ne pas modifier sans nouvelle décision consignée dans DECISION_LOG.md.
|
*/

return [

    'menage' => [

        // Âge en années révolues. Enfant : age < enfant_age_max_exclu (DEC-015 : 0-14 ans).
        'enfant_age_max_exclu' => 15,

        // Jeune : jeune_age_min <= age <= jeune_age_max (bornes incluses, DEC-015 : 15-35 ans).
        'jeune_age_min' => 15,
        'jeune_age_max' => 35,

        // Portée des compteurs d'instruction (DEC-016 / DEC-045 b) :
        //   'tous' : un compteur par membre selon son niveau scolaire (décision) ;
        //   'chef' : ancien comportement (niveau du chef seul), conservé pour retour arrière.
        'instruction_portee' => 'tous',

        // DEC-045 (d) : nombre_handicapes = somme des membres marqués handicapés (membres_menage.est_handicape).
        // TRANSITOIRE (DEC-047 lot 3, a04/a09) : le mobile actuel ne saisit le handicap qu'au niveau du ménage
        // (champ `handicap`). Tant que ce repli est vrai, ce nombre déclaré est conservé pour une fiche dont
        // AUCUN membre ne porte l'information ; dès qu'un membre la porte, seule la somme des membres compte
        // (NULL si l'information manque pour un autre membre). À passer à false quand le lot 3 est livré.
        'handicap_repli_declare' => true,

        // Niveau scolaire saisi (valeurs des listes du mobile, household.page.html) → compteur.
        // Une valeur absente de cette table n'est rattachée à aucun compteur (jamais devinée) :
        // les compteurs d'instruction restent NULL (instruction inconnue, DEC-019).
        'instruction_niveaux' => [
            'Aucun' => 'instruction_aucun',
            'Prescolaire' => 'instruction_prescolaire',
            'Préscolaire' => 'instruction_prescolaire',
            'Primaire' => 'instruction_primaire',
            'Moyen' => 'instruction_secondaire',
            'Secondaire' => 'instruction_secondaire',
            'Supérieur' => 'instruction_superieur',
            'Superieur' => 'instruction_superieur',
        ],
    ],

];
