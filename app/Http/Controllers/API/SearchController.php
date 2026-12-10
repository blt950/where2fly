<?php

namespace App\Http\Controllers\API;

use App\Helpers\AircraftHelper;
use App\Helpers\CalculationHelper;
use App\Helpers\ScoreHelper;
use App\Http\Controllers\Controller;
use App\Http\Resources\AirportResource;
use App\Http\Resources\SuggestedAirportResource;
use App\Models\Airport;
use App\Rules\AirportExists;
use App\Rules\ValidDestinations;
use App\Rules\ValidScores;
use Illuminate\Http\Request;

class SearchController extends Controller
{
    private const RANDOM_ANCHOR_ATTEMPTS = 20;

    public function search(Request $request)
    {

        /**
         *  Validate the request and mapping of arguments
         */
        $data = request()->validate([
            'departure' => ['nullable', new AirportExists],
            'arrival' => ['nullable', new AirportExists],
            'destinations' => ['sometimes', 'array', new ValidDestinations],
            'codeletter' => ['required', 'string', 'in:' . implode(',', AircraftHelper::codes())],
            'airtimeMin' => ['sometimes', 'numeric', 'between:0,24'],
            'airtimeMax' => ['sometimes', 'numeric', 'between:0,24'],
            'distanceMin' => ['sometimes', 'numeric', 'min:0'],
            'distanceMax' => ['sometimes', 'numeric', 'min:0'],
            'scores' => ['sometimes', 'array', new ValidScores],
            'metcondition' => ['sometimes', 'in:IFR,VFR,ANY'],
            'destinationWithRoutesOnly' => ['sometimes', 'numeric', 'between:-1,1'],
            'destinationRunwayLights' => ['sometimes', 'numeric', 'between:-1,1'],
            'destinationAirbases' => ['sometimes', 'numeric', 'between:-1,1'],
            'destinationAirportSize' => ['sometimes', 'array'],
            'temperatureMin' => ['sometimes', 'numeric', 'between:-60,60'],
            'temperatureMax' => ['sometimes', 'numeric', 'between:-60,60'],
            'elevationMin' => ['sometimes', 'numeric', 'between:-2000,18000'],
            'elevationMax' => ['sometimes', 'numeric', 'between:-2000,18000'],
            'rwyLengthMin' => ['sometimes', 'numeric', 'between:0,17000'],
            'rwyLengthMax' => ['sometimes', 'numeric', 'between:0,17000'],

            'arrivalWhitelist' => ['sometimes', 'array'],
            'limit' => ['sometimes', 'integer', 'between:1,30'],
        ]);

        $departure = $data['departure'] ?? null;
        $arrival = $data['arrival'] ?? null;
        $destinations = $data['destinations'] ?? ['continents' => null, 'countries' => null, 'states' => null];
        $codeletter = $data['codeletter'];
        $airtimeMin = $data['airtimeMin'] ?? 0;
        $airtimeMax = $data['airtimeMax'] ?? 24;
        $filterByScores = isset($data['scores']) ? array_map('intval', $data['scores']) : null;
        $metcon = $data['metcondition'] ?? null;
        $destinationRunwayLights = (int) ($data['destinationRunwayLights'] ?? 0);
        $destinationAirbases = (int) ($data['destinationAirbases'] ?? -1);
        $destinationAirportSize = ! empty($data['destinationAirportSize'] ?? []) ? $data['destinationAirportSize'] : ['small_airport', 'medium_airport', 'large_airport'];
        $temperatureMin = $data['temperatureMin'] ?? -60;
        $temperatureMax = $data['temperatureMax'] ?? 60;
        $elevationMin = $data['elevationMin'] ?? -2000;
        $elevationMax = $data['elevationMax'] ?? 18000;
        $rwyLengthMin = $data['rwyLengthMin'] ?? 0;
        $rwyLengthMax = $data['rwyLengthMax'] ?? 17000;
        $arrivalWhitelist = $data['arrivalWhitelist'] ?? null;
        $resultLimit = $data['limit'] ?? 10;

        [$minDistance, $maxDistance] = CalculationHelper::aircraftNmPerHourRange($codeletter, $airtimeMin, $airtimeMax);

        // Intersect the airtime-derived range with the explicit distance
        // filter (NM); either bound is unbounded when absent
        $minDistance = max($minDistance, $data['distanceMin'] ?? 0);
        if (isset($data['distanceMax'])) {
            $maxDistance = min($maxDistance, $data['distanceMax']);
        }

        if ($arrival && $departure) {
            return response()->json([
                'message' => 'You cannot search for both departure and arrival at the same time',
            ], 400);
        }

        // A blank ICAO draws a random anchor. Sending only the `arrival` key blank makes it the arrival, otherwise it's the departure
        $randomAnchor = ! $arrival && ! $departure;
        $anchorIsArrival = $arrival || ($randomAnchor && $request->has('arrival') && ! $request->has('departure'));
        $anchorRole = $anchorIsArrival ? 'arrival' : 'departure';
        $suggestionRole = $anchorIsArrival ? 'departure' : 'arrival';

        // Make sure the destinations input structure is valid
        if (is_array($destinations)) {
            if (array_key_exists('continents', $destinations) && ! is_array($destinations['continents']) && ! is_null($destinations['continents'])) {
                return response()->json([
                    'message' => 'Invalid destinations format. The continents key should be an array of continent codes or null.',
                ], 400);
            }

            if (
                array_key_exists('countries', $destinations) &&
                ! is_null($destinations['countries']) &&
                ! (is_array($destinations['countries']) || $destinations['countries'] === 'Domestic')
            ) {
                return response()->json([
                    'message' => 'Invalid destinations format. The countries key should be an array of country codes, string with content \'Domestic\' or null.',
                ], 400);
            }

            if (array_key_exists('states', $destinations) && ! is_array($destinations['states']) && ! is_null($destinations['states'])) {
                return response()->json([
                    'message' => 'Invalid destinations format. The states key should be an array of state codes prefixed with \'US-\' or null.',
                ], 400);
            }

        } else {
            return response()->json([
                'message' => 'Invalid destinations format. It should be an object with continents, countries and states keys.',
            ], 400);
        }

        /**
         *  Fetch the requested data
         */
        $anchorIds = null;
        $targetIds = null;
        if ($randomAnchor) {
            $basePool = fn () => Airport::airportOpen()->isAirportSize($destinationAirportSize)
                ->filterRunwayLengths($rwyLengthMin, $rwyLengthMax, $codeletter)->filterRunwayLights($destinationRunwayLights)
                ->filterAirbases($destinationAirbases)->has('metar');
            $anchorIds = $basePool()->pluck('airports.id');

            // A random anchor rarely lands within range of a narrow filter, so first draw a
            // matching suggestion and then pick the anchor around it
            $presenceScores = array_filter($filterByScores ?? [], fn ($value) => $value === 1);
            $regions = array_filter([
                'continents' => $destinations['continents'] ?? null,
                'countries' => is_array($destinations['countries'] ?? null) ? $destinations['countries'] : null,
                'states' => $destinations['states'] ?? null,
            ]);

            if ($presenceScores || $regions || $arrivalWhitelist) {
                $regions += ['continents' => null, 'countries' => null, 'states' => null];
                $targetIds = $basePool()->inContinent($regions)->inCountry($regions)->inState($regions)
                    ->returnOnlyWhitelistedIcao($arrivalWhitelist)
                    ->when($presenceScores, fn ($query) => $query->filterByScores($presenceScores))
                    ->pluck('airports.id');
            }
        }

        $airport = null;
        $suggestedAirports = collect();
        $candidatesAreDepartures = $anchorIsArrival;

        // A fixed anchor gives the same answer every time, so only random ones are worth retrying
        $maxAttempts = $randomAnchor ? self::RANDOM_ANCHOR_ATTEMPTS : 1;
        for ($attempt = 1; $attempt <= $maxAttempts && $suggestedAirports->isEmpty(); $attempt++) {

            if (! $randomAnchor) {
                $icao = $departure ?? $arrival;
                $airport = Airport::where('icao', $icao)->orWhere('local_code', $icao)->first();
            } elseif ($targetIds === null) {
                if ($anchorIds->isEmpty()) {
                    break;
                }
                $airport = Airport::find($anchorIds->random());
            } else {
                if ($targetIds->isEmpty()) {
                    break;
                }
                $target = Airport::find($targetIds->random());
                $airport = Airport::whereIn('airports.id', $anchorIds)->notIcao($target->icao)
                    ->withinDistance($target, $minDistance, $maxDistance, $target->icao)
                    ->inRandomOrder()
                    ->first();

                if (! $airport) {
                    continue;
                }
            }

            // Calculate the ETA for sorting
            $eta = $candidatesAreDepartures ? now() : CalculationHelper::forecastEtaSql($airport, $codeletter);

            // Phase 1: fetch the full candidate pool as thin id + score_count rows.
            // Selecting only the id keeps the grouped/sorted temp table in memory
            // (airports.* drags the GEOMETRY column in, forcing it to disk), while
            // the whole pool is still fetched so a refresh can shuffle up a
            // different subset among equally-scored airports.
            $airports = Airport::airportOpen()->notIcao($airport->icao)->isAirportSize($destinationAirportSize)
                ->inContinent($destinations)->inCountry($destinations, $airport->iso_country)->inState($destinations)
                ->withinDistance($airport, $minDistance, $maxDistance, $airport->icao)
                ->filterRunwayLengths($rwyLengthMin, $rwyLengthMax, $codeletter)->filterRunwayLights($destinationRunwayLights)
                ->filterAirbases($destinationAirbases)->filterByScores($filterByScores, $eta, $candidatesAreDepartures)
                ->returnOnlyWhitelistedIcao($arrivalWhitelist)
                ->select('airports.id')
                ->sortByScores(($filterByScores) ? array_keys($filterByScores) : ScoreHelper::weatherTypes(), $eta, $candidatesAreDepartures)
                ->has('metar')
                ->get();

            // Shuffle within equal-score buckets and limit the results to 20
            $airports = $airports->groupBy('score_count')->map(function ($group) {
                return $group->shuffle();
            })->flatten(1)->take(20);

            // Phase 2: hydrate only the picked airports, preserving the shuffled order
            $airportIds = $airports->pluck('id')->all();
            $scoreCounts = $airports->pluck('score_count', 'id');

            $airports = Airport::with('runways', 'scores', 'metar', 'taf.forecasts')
                ->findMany($airportIds)
                ->sortBy(fn ($suggested) => array_search($suggested->id, $airportIds))->values()
                ->each(fn ($suggested) => $suggested->score_count = $scoreCounts->get($suggested->id));

            $suggestedAirports = $airports->filterWithCriteria($airport, $codeletter, $metcon, $temperatureMin, $temperatureMax, $elevationMin, $elevationMax, $candidatesAreDepartures);
        }

        if ($randomAnchor && $suggestedAirports->isEmpty()) {
            return response()->json([
                'message' => 'No suitable airport combination could be found with given criteria',
            ], 404);
        }

        $suggestedAirports = $suggestedAirports->values()->each(fn ($suggested, $i) => $suggested->rank = $i + 1);

        /**
         *  Prepare the data for the response
         */
        $highlighted = array_keys(array_filter($filterByScores ?? [], fn ($value) => $value === 1));

        [$airportData, $suggestionData] = $this->prepareAirportData($airport, $suggestedAirports, ! $anchorIsArrival);
        $airportData->withBookingsLabel('Bookings on ' . $anchorRole);
        $suggestionData->collection->each(fn ($resource) => $resource->withBookingsLabel('Bookings on ' . $suggestionRole)->withHighlighted($highlighted));

        // Send the response
        return response()->json([
            'message' => 'Success',
            'data' => [
                'departure' => $anchorIsArrival ? $suggestionData : $airportData,
                'arrivals' => $anchorIsArrival ? $airportData : $suggestionData,
            ],
            'meta' => [
                'anchor' => $airport->icao,
                'anchorRole' => $anchorRole,
                'suggestionRole' => $suggestionRole,
                'randomAnchor' => $randomAnchor,
                'generatedAt' => now()->toIso8601ZuluString(),
                // The site's "none of the airports in your range has interesting weather or ATC" hint
                'noInterestingScores' => $suggestedAirports->isNotEmpty() && $suggestedAirports->first()->scores->isEmpty(),
            ],
        ], 200);

    }

    public function prepareAirportData($airport, $suggestedAirports, bool $anchorIsDeparture = false)
    {
        [$scores] = $airport->scoresAtEta(now(), $anchorIsDeparture);
        $airport->setRelation('scores', $scores);

        return [
            new AirportResource($airport),
            SuggestedAirportResource::collection($suggestedAirports),
        ];
    }
}
