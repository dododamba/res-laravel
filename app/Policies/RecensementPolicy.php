<?php

namespace App\Policies;

use App\Policies\Concerns\AuthorizesFieldRecords;

/**
 * SEC-024 — écriture des fiches Recensement depuis le back-office (création, modification, archivage).
 * Découverte automatique (App\Models\Recensement → App\Policies\RecensementPolicy).
 */
class RecensementPolicy
{
    use AuthorizesFieldRecords;
}
