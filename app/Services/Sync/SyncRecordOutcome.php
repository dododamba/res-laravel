<?php

namespace App\Services\Sync;

use RuntimeException;

/**
 * Interruption contrôlée du traitement d'une fiche : porte le résultat à renvoyer (refus, conflit)
 * et provoque l'annulation de la transaction de la fiche (aucune écriture partielle).
 * Usage interne à SyncPushService.
 */
final class SyncRecordOutcome extends RuntimeException
{
    public function __construct(public readonly SyncRecordResult $result)
    {
        parent::__construct($result->message);
    }
}
