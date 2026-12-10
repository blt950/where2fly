<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Resources\AirportDetailResource;
use App\Http\Resources\AirportSearchResource;
use App\Models\Airport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AirportController extends Controller
{
    private const SEARCH_LIMIT = 10;

    /**
     * Autocomplete: ICAO, IATA, local code or name prefix, exact code matches first.
     */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:64'],
        ]);

        $q = trim($data['q']);
        $prefix = addcslashes($q, '\\%_') . '%';

        $airports = Airport::airportOpen()
            ->select('id', 'icao', 'iata_code', 'local_code', 'name', 'iso_country', 'type', 'coordinates')
            ->where(fn ($query) => $query
                ->where('icao', 'like', $prefix)
                ->orWhere('iata_code', 'like', $prefix)
                ->orWhere('local_code', 'like', $prefix)
                ->orWhere('name', 'like', $prefix))
            ->orderByRaw('CASE WHEN icao = ? OR iata_code = ? OR local_code = ? THEN 0 ELSE 1 END', [$q, $q, $q])
            // Bigger airports first; FIELD() gives other types 0, so they sort last
            ->orderByRaw("FIELD(type, 'small_airport', 'medium_airport', 'large_airport') DESC")
            ->orderBy('icao')
            ->limit(self::SEARCH_LIMIT)
            ->get();

        return response()->json([
            'message' => 'Success',
            'data' => AirportSearchResource::collection($airports),
        ], 200);
    }

    /**
     * The airport card: the airport with its runways and notable info, scores windowed at now.
     */
    public function show(string $icao): JsonResponse
    {
        $icao = strtoupper($icao);

        $airport = Airport::with(['runways', 'scores', 'metar', 'taf.forecasts', 'notableAirport', 'notableAirportTags'])
            ->where('icao', $icao)->orWhere('local_code', $icao)
            ->first();

        if (! $airport) {
            return response()->json(['message' => 'Airport not found'], 404);
        }

        [$scores] = $airport->scoresAtEta(now());
        $airport->setRelation('scores', $scores);

        return response()->json([
            'message' => 'Success',
            'data' => new AirportDetailResource($airport),
        ], 200);
    }
}
