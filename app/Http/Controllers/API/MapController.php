<?php

namespace App\Http\Controllers\API;

use App\Helpers\MapHelper;
use App\Http\Controllers\Controller;
use App\Models\Airline;
use App\Models\Airport;
use App\Models\Flight;
use App\Models\UserList;
use App\Sceneries\SceneryLookup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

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

        // 2. Ask the providers, and add what we have ourselves
        $sceneries = SceneryLookup::at(Airport::where('icao', $airportIcao)->firstOrFail());

        // 3. Return response
        $response = empty($sceneries)
            ? response()->json(['message' => 'Scenery not found'], 404)
            : response()->json(['message' => 'Success', 'data' => $sceneries], 200);

        // Apache holds the connection open while deferred lookups run: only the length tells the browser it has it all
        return $response->header('Content-Length', strlen($response->getContent()));
    }
}
