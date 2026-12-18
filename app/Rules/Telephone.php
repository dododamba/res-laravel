<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * [FORM-001] Format d'un numéro de téléphone RENSEIGNÉ (un téléphone vide est accepté : champ facultatif,
 * à combiner avec `nullable`). 8 à 15 chiffres, « + » initial possible, séparateurs espace . - ( ).
 * Même règle que le mobile (`pages/forms/optional-fields.ts`).
 */
class Telephone implements ValidationRule
{
    public const MESSAGE = 'Numéro de téléphone invalide : 8 à 15 chiffres attendus (ou laisser vide).';

    public static function isValid(string $value): bool
    {
        $digits = preg_replace('/\D/', '', $value);

        return preg_match('/^\+?[0-9 .()\-]+$/', $value) === 1
            && strlen($value) <= 50
            && strlen($digits) >= 8 && strlen($digits) <= 15;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_scalar($value) || ! self::isValid(trim((string) $value))) {
            $fail(self::MESSAGE);
        }
    }
}
