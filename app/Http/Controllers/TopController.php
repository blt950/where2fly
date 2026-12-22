<?php

namespace App\Http\Controllers;

use App\Helpers\AircraftHelper;
use App\Helpers\CountryHelper;
use App\Helpers\MapHelper;
use App\Helpers\ScoreHelper;
use App\Models\Airport;
use App\Models\AirportScore;
use App\View\AirportPresenter;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class TopController extends Controller
{
    /**
     * List all top airports
     */
    public function index(Request $request, ?string $continent = null): Response
    {
        $exclude = $request->input('exclude');
        if (isset($continent)) {
            $continent = strtoupper($continent);
            abort_unless(array_key_exists($continent, CountryHelper::CONTINENTS), 404);
        }

        // Defaults to JM; 'all' explicitly disables the aircraft filter
        $aircraft = $request->input('aircraft', 'JM');
        if ($aircraft === 'all') {
            $aircraft = null;
        } elseif (! AircraftHelper::isValidCode($aircraft)) {
            $aircraft = 'JM';
        }

        $airports = AirportScore::getTopAirports($continent, null, 30, $exclude, $aircraft)
            ->pluck('airport');

        return Inertia::render('Top', [
            'airports' => $airports->values()->map(fn (Airport $airport, int $index) => [
                'rank' => $index + 1,
                ...AirportPresenter::summary($airport),
                'scores' => AirportPresenter::scoreIcons($airport),
            ]),
            'airportMapData' => (object) MapHelper::generateAirportMapDataFromAirports($airports),
            'continent' => $continent,
            'exclude' => $exclude,
            'aircraft' => $aircraft,
            'continents' => CountryHelper::CONTINENTS,
            'aircraftTypes' => collect(AircraftHelper::TYPES)->map(fn ($type) => ['name' => $type['name']]),
            'scoreTypes' => ScoreHelper::TYPES,
        ])->withViewData([
            'title' => 'Top List',
            'metaDescription' => 'Destinations with the worst weather right now',
        ]);
    }
}
