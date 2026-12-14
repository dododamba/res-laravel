<?php

namespace App\Exceptions;

use Exception;
use Throwable;

/**
 * Message d'erreur montrable à l'utilisateur, sans détail interne (SQL, chemin, trace). BE-007.
 *
 * Sont considérés comme rédigés pour l'utilisateur : DuplicateRecordException et les
 * `new Exception("…")` levées directement par le code applicatif (classe exacte Exception,
 * jamais utilisée telle quelle par le framework pour une erreur technique). Toute autre
 * exception est journalisée (report) et remplacée par le message générique fourni.
 */
final class PublicErrorMessage
{
    public static function from(Throwable $e, string $fallback = 'Erreur technique lors du traitement.'): string
    {
        if ($e instanceof DuplicateRecordException || get_class($e) === Exception::class) {
            return $e->getMessage();
        }

        report($e);

        return $fallback;
    }
}
