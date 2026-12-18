<?php

namespace App\Services\Census;

use App\Models\Parameters\Carre;
use App\Models\Parameters\Secteur;

/**
 * [FORM-001] Cohérence géographique quartier > carré > secteur, carré et secteur étant facultatifs.
 *
 * Ne signale qu'une incohérence PROUVÉE par le référentiel : un secteur qui n'est rattaché à aucun carré
 * ne peut pas être contrôlé, il est accepté. Rien n'est deviné ni corrigé ici.
 */
class LocationConsistency
{
    /** Quartier du carré, NULL si le carré est inconnu ou non rattaché. */
    public static function quartierOfCarre(?string $carreId): ?string
    {
        if ($carreId === null || $carreId === '') {
            return null;
        }
        $quartierId = Carre::query()->whereKey($carreId)->value('quartier_id');

        return $quartierId === null ? null : (string) $quartierId;
    }

    /** Message d'erreur si le carré n'est pas dans le quartier ; NULL si cohérent ou non renseigné. */
    public static function carreError(?string $carreId, ?string $quartierId): ?string
    {
        if (empty($carreId) || empty($quartierId)) {
            return null;
        }

        return self::quartierOfCarre($carreId) === (string) $quartierId ? null : "Ce carré n'appartient pas au quartier sélectionné.";
    }

    /** Message d'erreur si le secteur n'est pas dans le carré (ou, sans carré, dans le quartier). */
    public static function secteurError(?string $secteurId, ?string $carreId, ?string $quartierId): ?string
    {
        if (empty($secteurId)) {
            return null;
        }
        $carreDuSecteur = Secteur::query()->whereKey($secteurId)->value('carre_id');
        if ($carreDuSecteur === null) {
            return null; // secteur non rattaché dans le référentiel : rien à comparer
        }
        if (! empty($carreId)) {
            return (string) $carreDuSecteur === (string) $carreId ? null : "Ce secteur n'appartient pas au carré sélectionné.";
        }
        $quartierDuSecteur = self::quartierOfCarre((string) $carreDuSecteur);
        if (empty($quartierId) || $quartierDuSecteur === null) {
            return null;
        }

        return $quartierDuSecteur === (string) $quartierId ? null : "Ce secteur n'appartient pas au quartier sélectionné.";
    }
}
