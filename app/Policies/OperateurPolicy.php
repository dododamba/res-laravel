<?php

namespace App\Policies;

use App\Policies\Concerns\AuthorizesFieldRecords;

/**
 * SEC-024 — écriture des fiches Operateur depuis le back-office (création, modification, archivage).
 * Découverte automatique (App\Models\Operateur → App\Policies\OperateurPolicy).
 */
class OperateurPolicy
{
    use AuthorizesFieldRecords;
}
