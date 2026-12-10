<?php

namespace App\Http\Controllers\API;

use App\Helpers\AircraftHelper;
use App\Http\Controllers\Controller;
use App\Http\Controllers\TopController as WebTopController;
use App\Http\Resources\AirportResource;
use App\Models\AirportScore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TopController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'continent' => ['sometimes', Rule::in(array_keys(WebTopController::CONTINENTS))],
            'limit' => 'sometimes|integer|between:1,30',
            ...self::sharedRules(),
        ]);

        return $this->respond($data['continent'] ?? null, null, $data);
    }

    public function indexWhitelist(Request $request): JsonResponse
    {
        $data = $request->validate([
            'whitelist' => 'required|array',
            'limit' => 'sometimes|integer|between:1,30',
            ...self::sharedRules(),
        ]);

        return $this->respond(null, $data['whitelist'], $data);
    }

    private static function sharedRules(): array
    {
        return [
            'aircraft' => ['sometimes', 'string', Rule::in([...AircraftHelper::codes(), 'all'])],
            'exclude' => ['sometimes', 'nullable', Rule::in(['vatsim'])],
        ];
    }

    private function respond(?string $continent, ?array $whitelist, array $data): JsonResponse
    {
        // No filter by default, unlike the web Top List's JM, so existing API clients keep the same list
        $aircraft = $data['aircraft'] ?? null;
        $aircraft = $aircraft === 'all' ? null : $aircraft;

        $airportScores = AirportScore::getTopAirports($continent, $whitelist, $data['limit'] ?? 10, $data['exclude'] ?? null, $aircraft);
        $airports = $airportScores->pluck('airport')->values()->each(fn ($airport, $i) => $airport->rank = $i + 1);

        return response()->json([
            'message' => 'Success',
            'data' => AirportResource::collection($airports),
        ], 200);
    }
}
