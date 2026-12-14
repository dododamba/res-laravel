<?php

/*
|--------------------------------------------------------------------------
| Paramètres métier du recensement (point unique de configuration)
|--------------------------------------------------------------------------
|
| DEC-042 : les compteurs du ménage (nombre_*, instruction_*) sont calculés par le serveur
| à partir des membres (table membres_menage, DEC-014). Les seuils ci-dessous sont ceux que
| le mobile applique aujourd'hui (rescencement-mob household.page.ts:207-226 :
| « if (m.age < 15) enfant ; if (m.age >= 15 && m.age <= 35) jeune »).
|
| PROVISOIRE — DEC-015 en attente humain (définitions officielles « enfant » / « jeune »).
| PROVISOIRE — DEC-016 en attente humain (compteurs d'instruction : chef seul ou tous les membres).
| Ne pas modifier sans décision consignée dans PROJECT_STABILIZATION/DECISION_LOG.md.
|
*/

return [

    'menage' => [

        // Âge en années révolues. Enfant : age < enfant_age_max_exclu (PROVISOIRE DEC-015).
        'enfant_age_max_exclu' => 15,

        // Jeune : jeune_age_min <= age <= jeune_age_max (bornes incluses, PROVISOIRE DEC-015).
        'jeune_age_min' => 15,
        'jeune_age_max' => 35,

        // Portée des compteurs d'instruction (PROVISOIRE DEC-016) :
        //   'chef' : comportement actuel (mobile : seul le niveau du chef est saisi, la synchronisation
        //            le convertit en un seul compteur à 1) ;
        //   'tous' : un compteur par membre selon son niveau scolaire.
        'instruction_portee' => 'chef',

        // Niveau scolaire saisi (valeurs des listes du mobile) → compteur. Une valeur absente de
        // cette table n'est rattachée à aucun compteur (jamais devinée) : les compteurs restent NULL
        // et la fiche est marquée incomplète.
        'instruction_niveaux' => [
            'Aucun' => 'instruction_aucun',
            'Primaire' => 'instruction_primaire',
            'Moyen' => 'instruction_secondaire',
            'Secondaire' => 'instruction_secondaire',
            'Supérieur' => 'instruction_superieur',
            'Superieur' => 'instruction_superieur',
        ],
    ],

];
