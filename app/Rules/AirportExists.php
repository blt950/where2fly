<?php

namespace App\Rules;

use App\Models\Airport;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

class AirportExists implements ValidationRule
{
    /**
     * Run the validation rule.
     *
     * @param  Closure(string): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {

        $exists = Airport::byCode((string) $value)->exists();

        if (! $exists) {
            $fail('Airport not found.');
        }

    }
}
