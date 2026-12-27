<?php

namespace App\Http\Controllers\API;

use App\Helpers\FlightsimApiHelper;
use App\Helpers\FlightsimLookupHelper;
use App\Helpers\MapHelper;
use App\Helpers\SceneryHelper;
use App\Http\Controllers\Controller;
use App\Models\Airline;
use App\Models\Airport;
use App\Models\Flight;
use App\Models\Scenery;
use App\Models\SceneryDeveloper;
use App\Models\Simulator;
use App\Models\UserList;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;

class MapController extends Controller
{
    /**
     * Check if user is authenticated
     */
    public function isAuthenticated(Request $request)
    {
        $loggedIn = Auth::guard('sanctum')->check();

        return response()->json(['message' => 'Authenticated', 'data' => $loggedIn], 200);
    }

    /**
     * Get airports from lists
     *
     * Hidden lists are included, carrying their flag: the map draws them as unchecked toggles
     * rather than dropping them, so a list can be brought back without leaving the map.
     */
    public function getListAirports()
    {
        $userLists = UserList::where('user_id', Auth::id())->with('airports')->get();

        return response()->json(['message' => 'Success', 'data' => MapHelper::generateListMapData($userLists)], 200);
    }

    /**
     * One flag behind both the map's list toggles and the lists page's show/hide buttons.
     */
    public function setListVisibility(Request $request, UserList $list)
    {
        $this->authorize('update', $list);

        $list->hidden = $request->validate(['hidden' => ['required', 'boolean']])['hidden'];
        $list->save();

        return response()->json(['message' => 'Success', 'data' => ['id' => $list->id, 'hidden' => $list->hidden]], 200);
    }

    /**
     * Get airport map data from ICAO
     */
    public function getMapdataFromIcao(Request $request)
    {
        $data = request()->validate([
            'icao' => ['required', 'exists:airports,icao'],
        ]);

        $airport = Airport::where('icao', $data['icao'])->first();
        $airportMapData = MapHelper::generateAirportMapDataFromAirports(collect([$airport]));

        if (isset($airport)) {
            return response()->json(['message' => 'Success', 'data' => $airportMapData], 200);
        } else {
            return response()->json(['message' => 'Airport not found'], 404);
        }
    }

    /**
     * Get the airport list for airport card
     */
    public function getAirport(Request $request)
    {
        $data = request()->validate([
            'primaryAirport' => ['nullable', 'exists:airports,id'],
            'secondaryAirport' => ['required', 'exists:airports,id'],
            'reverseDirection' => ['nullable'],
            'highlightedAircrafts' => ['nullable', 'array'],
        ]);

        $primaryAirport = $data['primaryAirport'];
        $secondaryAirport = $data['secondaryAirport'];
        $direction = $data['reverseDirection'];
        $highlightedAircrafts = isset($data['highlightedAircrafts']) ? collect($data['highlightedAircrafts']) : null;

        // If direction is set, let's search for airlines
        $airlines = null;
        if (isset($direction)) {
            $flights = null;
            $arrivalAirportColumn = $direction == true ? 'airport_dep_id' : 'airport_arr_id';
            $departureAirportColumn = $direction == true ? 'airport_arr_id' : 'airport_dep_id';

            // Get flights and airlines for the suggested airports
            $flights = Flight::select('id', 'airline_icao')->where('seen_counter', '>', 3)->where($arrivalAirportColumn, $secondaryAirport)->where($departureAirportColumn, $primaryAirport)->with('aircrafts')->get();
            $airlines = Airline::whereIn('icao_code', $flights->pluck('airline_icao')->unique())->get();

            // Highlight airlines that have the aircrafts in the list
            if (isset($highlightedAircrafts)) {
                foreach ($flights as $flight) {
                    foreach ($flight->aircrafts as $aircraft) {
                        if ($highlightedAircrafts->contains($aircraft->icao)) {
                            $airlineIcao = $airlines->where('icao_code', $flight->airline_icao);
                            if ($airlineIcao && $airlineIcao->count() > 0) {
                                $airlineIcao->first()->highlighted = true;
                            }
                        }
                    }
                }
            }

        }

        $airport = Airport::select('id', 'icao', 'name', 'iso_country')
            ->with([
                'runways' => fn ($q) => $q->usable(),
                'notableAirport', 'notableAirportTags', 'metar', 'taf',
            ])
            ->where('id', $secondaryAirport)->first();
        $metar = isset($airport->metar) ? $airport->metar->metar : null;
        $taf = optional($airport->taf)->raw_text;

        // Add name of country
        $airport->country = getCountryName($airport->iso_country);

        // Get lists which this airport is present
        $lists = Auth::check() ? UserList::where('user_id', Auth::id())->where('public', false)->whereHas('airports', function ($query) use ($secondaryAirport) {
            $query->where('airport_id', $secondaryAirport);
        })->get() : collect();

        // Get notable airport data if applicable
        $notable = null;
        $notableAirport = $airport->notableAirport;
        $notableTags = $airport->notableAirportTags;
        if ($notableAirport && $notableTags->count() > 0) {
            $notable = [
                'description' => $notableAirport->description,
                'source' => $notableAirport->source_url,
                'source_tld' => parse_url($notableAirport->source_url, PHP_URL_HOST),
                'tags' => MapHelper::getNotableCategories($notableTags->pluck('category')),
            ];
        }

        // Don't leak the raw relations into the airport payload; they're exposed via `notable` above.
        $airport->unsetRelation('notableAirport')->unsetRelation('notableAirportTags');

        if (isset($airport)) {
            return response()->json(['message' => 'Success', 'data' => [
                'airport' => $airport->toArray(),
                'metar' => $metar,
                'taf' => $taf,
                'airlines' => $airlines,
                'lists' => $lists,
                'notable' => $notable,
            ]], 200);
        } else {
            return response()->json(['message' => 'Airport not found'], 404);
        }
    }

    /**
     * Get flights for the airport pair and given airline
     */
    public function getFlights(Request $request)
    {
        $data = request()->validate([
            'departureAirportId' => ['required', 'exists:airports,id'],
            'arrivalAirportId' => ['required', 'exists:airports,id'],
            // Without one, every airline's flights on the route: the card filters them itself
            'airlineId' => ['nullable', 'exists:airlines,icao_code'],
            'highlightedAircrafts' => ['nullable', 'array'],
        ]);

        $airlineIcao = $data['airlineId'] ?? null;
        $highlightedAircrafts = isset($data['highlightedAircrafts']) ? collect($data['highlightedAircrafts']) : null;

        $flights = Flight::where('seen_counter', '>', 3)
            ->where('airport_dep_id', $data['departureAirportId'])
            ->where('airport_arr_id', $data['arrivalAirportId'])
            ->when($airlineIcao, fn ($query) => $query->where('airline_icao', $airlineIcao))
            ->whereHas('airline')
            ->with('aircrafts', 'airline:id,name,iata_code,icao_code')
            ->orderByDesc('last_seen_at')
            ->get();

        // Highlight flights flown with one of the searched aircraft
        if (isset($highlightedAircrafts)) {
            foreach ($flights as $flight) {
                $flight->highlighted = $flight->aircrafts->contains(fn ($aircraft) => $highlightedAircrafts->contains($aircraft->icao));
            }
        }

        // The selected airline is among the route's own, already loaded with the flights
        $airlines = $flights->pluck('airline')->unique('icao_code')->sortBy('name')->values();

        return response()->json(['message' => 'Success', 'data' => [
            'flights' => $flights,
            'airlines' => $airlines,
            'airline' => $airlineIcao ? $airlines->firstWhere('icao_code', $airlineIcao) : null,
        ]], 200);
    }

    /**
     * Get scenery
     */
    public function getScenery(Request $request)
    {
        // 1. Validate input
        $airportIcao = request()->validate([
            'airportIcao' => ['required', 'exists:airports,icao'],
        ])['airportIcao'];

        // 2. Ask FSAddonCompare, and flightsim.to unless it was asked about this airport today
        $fsacResponse = $this->fetchSceneries(strtoupper($airportIcao));

        // 3. Decide how to handle response
        if ($fsacResponse?->successful()) {
            $returnData = $this->handleSuccessfulFsacResponse($fsacResponse, $airportIcao);
        } else {
            // If FSAddonCompare API fails, get local sceneries
            $returnData = $this->handleFsacFailure($airportIcao);
        }

        // 4. Sort sceneries
        SceneryHelper::sortSceneries($returnData);

        // 5. Return response
        if (! empty($returnData)) {
            return response()->json(['message' => 'Success', 'data' => $returnData], 200);
        } else {
            return response()->json(['message' => 'Scenery not found'], 404);
        }
    }

    /**
     * Ask both sources at once. What flightsim.to has is stored, and reaches the visitor with our own
     * sceneries. The FSAddonCompare response is returned, or null if it was unreachable.
     */
    private function fetchSceneries(string $airportIcao): ?Response
    {
        $askFlightsim = FlightsimLookupHelper::begin($airportIcao);

        $responses = Http::pool(function (Pool $pool) use ($airportIcao, $askFlightsim) {
            $pool->as('fsac')->withHeaders([
                'Authorization' => config('app.fsaddoncompare_key'),
            ])->timeout(5)->get('https://api.fsaddoncompare.com/partner/search/icao/' . $airportIcao);

            if ($askFlightsim) {
                FlightsimApiHelper::sendSearch($pool->as('fsto'), FlightsimLookupHelper::filters($airportIcao));
            }
        });

        if ($askFlightsim) {
            FlightsimLookupHelper::finish($airportIcao, $responses['fsto'] ?? null);
        }

        // An unreachable host comes back from the pool as an exception
        return $responses['fsac'] instanceof Response ? $responses['fsac'] : null;
    }

    /**
     * Handle successful FSAddonCompare response
     */
    private function handleSuccessfulFsacResponse($fsacResponse, $airportIcao)
    {
        // Prepare references
        $returnData = [];
        $supportedApiSimulators = [
            'MSFS2024' => Simulator::find(11),
            'MSFS2020' => Simulator::find(1),
        ];

        // Run through results and decide actions. "results" is null when the airport is unknown
        // to FSAddonCompare, which still comes back as a 200.
        $fsacBody = json_decode($fsacResponse->body(), false);
        $fsacSceneries = collect(is_object($fsacBody) ? ($fsacBody->results ?? []) : []);
        $seenSourceReferenceIds = [];
        $seenLinks = [];
        $seenPaywareDevelopers = [];
        foreach ($fsacSceneries as $scenery) {

            // Get id for the product
            $fsacId = $scenery->id;

            // Skip blacklisted developers (due to irrelevant addons or duplicates)
            if (in_array(strtolower($scenery->developer), ['microsoft', 'va systems'])) {
                continue;
            }

            // Find developer in question, or create them
            $sceneryDeveloperModel = SceneryDeveloper::where('icao', $airportIcao)->where('developer', $scenery->developer)->with('sceneries')->first();
            if ($sceneryDeveloperModel == null) {
                // Let's create the scenery developer that doesn't exist
                $sceneryDeveloperModel = SceneryDeveloper::create([
                    'icao' => strtoupper($airportIcao),
                    'developer' => $scenery->developer,
                    'airport_id' => Airport::where('icao', $airportIcao)->first()->id,
                ]);
            }

            // Loop through all supported simulators and create or update the sceneries table
            foreach ($scenery->simulatorVersions as $compatibleSimulator) {

                $simulatorId = isset($supportedApiSimulators[$compatibleSimulator]) ? $supportedApiSimulators[$compatibleSimulator]->id : null;
                if (! $simulatorId) {
                    continue;
                }

                // Find the official or market store link
                $officialOrMarketStoreLink = SceneryHelper::findOfficialOrMarketStore($scenery->prices, $compatibleSimulator);
                if ($officialOrMarketStoreLink == null) {
                    continue;
                }

                // Find the cheapest store and official or market store for the scenery
                $cheapestStore = SceneryHelper::findCheapestStore($scenery->prices, $compatibleSimulator);

                $sceneryModel = $sceneryDeveloperModel->sceneries->where('simulator_id', $simulatorId)->where('source_reference_id', $fsacId)->first();
                if ($sceneryModel == null) {
                    // Let's create the scenery that doesn't exist
                    $sceneryModel = Scenery::create([
                        'scenery_developer_id' => $sceneryDeveloperModel->id,
                        'simulator_id' => $supportedApiSimulators[$compatibleSimulator]->id,
                        'link' => $officialOrMarketStoreLink,
                        'payware' => $cheapestStore->currencyPrice->EUR > 0,
                        'published' => true,
                        'source' => 'fsaddoncompare',
                        'source_reference_id' => $fsacId,
                    ]);
                } else {
                    // Check if the link has changed and update it
                    if ($sceneryModel->link != $officialOrMarketStoreLink) {
                        $sceneryModel->link = $officialOrMarketStoreLink;
                        $sceneryModel->save();
                    }
                }

                // Add scenery to return data
                $returnData[$supportedApiSimulators[$compatibleSimulator]->shortened_name][] = SceneryHelper::prepareSceneryData($sceneryDeveloperModel, $sceneryModel, [
                    'link' => $scenery->link,
                    'cheapestStore' => $cheapestStore->store,
                    'cheapestPrice' => $cheapestStore->currencyPrice,
                    'onSale' => $cheapestStore->onSale ?? null,
                    'oldPrice' => $cheapestStore->currencyOldPrice ?? null,
                    'ratingAverage' => $scenery->ratingAverage,
                    'payware' => $cheapestStore->currencyPrice->EUR > 0,
                    'fsac' => true,
                ]);

                $seenSourceReferenceIds[] = $fsacId;
                $seenLinks[$simulatorId][] = SceneryHelper::normalizeLink($officialOrMarketStoreLink);
                if ($cheapestStore->currencyPrice->EUR > 0) {
                    $seenPaywareDevelopers[$simulatorId][] = mb_strtolower($scenery->developer);
                }
            }

        }

        // Add our own local sceneries which are not covered by FSAddonCompare
        SceneryHelper::fetchW2fSceneries($returnData, $airportIcao, $seenSourceReferenceIds, $seenLinks, $seenPaywareDevelopers);

        return $returnData;
    }

    /**
     * Handle FSAddonCompare failure or timeout by returning sceneries from the cache instead
     */
    private function handleFsacFailure($airportIcao)
    {
        $returnData = [];
        SceneryHelper::fetchW2fSceneries($returnData, $airportIcao);

        return $returnData;
    }
}
