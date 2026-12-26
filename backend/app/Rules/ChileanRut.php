<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

class ChileanRut implements ValidationRule
{
    /**
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $compact = strtoupper((string) preg_replace('/[^0-9K]/i', '', (string) $value));

        if (! preg_match('/^(\d{1,8})([0-9K])$/', $compact, $matches) || (int) $matches[1] === 0) {
            $fail('El :attribute debe contener un RUT chileno válido.');

            return;
        }

        $sum = 0;
        $factor = 2;

        foreach (array_reverse(str_split($matches[1])) as $digit) {
            $sum += (int) $digit * $factor;
            $factor = $factor === 7 ? 2 : $factor + 1;
        }

        $remainder = 11 - ($sum % 11);
        $expectedVerifier = match ($remainder) {
            11 => '0',
            10 => 'K',
            default => (string) $remainder,
        };

        if ($matches[2] !== $expectedVerifier) {
            $fail('El :attribute debe contener un RUT chileno válido.');
        }
    }
}
