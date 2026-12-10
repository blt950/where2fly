<?php

namespace App\Http\Controllers\API;

use App\Helpers\AircraftHelper;
use App\Helpers\CountryHelper;
use App\Helpers\ScoreHelper;
use App\Helpers\SearchOptionsHelper;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

class ConfigController extends Controller
{
    /**
     * The option lists the search form and Top List are built from, so clients never hardcode them.
     */
    public function index(): JsonResponse
    {
        return response()->json([
            'message' => 'Success',
            'data' => [
                'continents' => CountryHelper::CONTINENTS,
                'destinations' => SearchOptionsHelper::destinations(),
                'aircraftTypes' => array_map(fn ($type) => [
                    'name' => $type['name'],
                    'description' => $type['description'],
                ], AircraftHelper::TYPES),
                'scoreTypes' => ScoreHelper::TYPES,
                'defaults' => SearchOptionsHelper::DEFAULTS,
            ],
        ], 200)->header('Cache-Control', 'public, max-age=3600');
    }
}
