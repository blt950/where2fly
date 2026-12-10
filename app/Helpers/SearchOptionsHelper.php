<?php

namespace App\Helpers;

class SearchOptionsHelper
{
    /** The search form's slider bounds, matching the API search validation and its fallbacks */
    public const DEFAULTS = [
        'airtimeMin' => 0,
        'airtimeMax' => 24,
        'elevationMin' => -2000,
        'elevationMax' => 18000,
        'rwyLengthMin' => 0,
        'rwyLengthMax' => 17000,
        'temperatureMin' => -60,
        'temperatureMax' => 60,
    ];

    /**
     * The destination dropdown: continents prefixed 'C-', states 'US-', countries bare.
     */
    public static function destinations(): array
    {
        return [
            'Anywhere' => 'Anywhere',
            'Domestic' => 'Domestic Only',
            'Continents' => [
                'C-AF' => 'Africa',
                'C-AS' => 'Asia',
                'C-EU' => 'Europe',
                'C-NA' => 'North America',
                'C-SA' => 'South America',
                'C-OC' => 'Oceania',
            ],
            'Countries' => CountryHelper::names(),
            'US States' => [
                ...array_combine(array_map(fn ($key) => 'US-' . $key, array_keys(CountryHelper::US_STATES)), CountryHelper::US_STATES),
            ],
        ];
    }
}
