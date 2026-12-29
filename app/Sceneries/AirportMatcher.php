<?php

namespace App\Sceneries;

use App\Models\Airport;

/**
 * Works out which airport a scenery is for.
 */
class AirportMatcher
{
    private const TITLE_RADIUS_NM = 5;

    private const NEAREST_RADIUS_NM = 2;

    /**
     * Every airport by ident and in 1°×1° cells. The flag marks ICAO-shaped idents (4 alphanumerics),
     * which the nearest-airport fallback prefers over local idents like `09J` or `RO-0017`.
     *
     * @param  list<string>|null  $idents  only these airports, and no cells: the nearest of a few isn't the nearest
     * @return array{byIcao: array<string, array{0: int, 1: float, 2: float, 3: bool}>, grid: array<string, list<string>>}
     */
    public static function index(?array $idents = null): array
    {
        $index = ['byIcao' => [], 'grid' => []];
        $airports = Airport::query()->toBase()
            ->select('id', 'icao')
            ->selectRaw('ST_Latitude(coordinates) AS lat, ST_Longitude(coordinates) AS lon')
            ->when($idents !== null, fn ($query) => $query->whereIn('icao', $idents))
            ->cursor();

        foreach ($airports as $airport) {
            if ($airport->lat === null || $airport->lon === null || $airport->icao === null || $airport->icao === '') {
                continue;
            }
            $index['byIcao'][$airport->icao] = [(int) $airport->id, (float) $airport->lat, (float) $airport->lon, self::isIcaoShaped($airport->icao)];
            if ($idents === null) {
                $index['grid'][self::gridKey(floor($airport->lat), floor($airport->lon))][] = $airport->icao;
            }
        }

        return $index;
    }

    public static function isIcaoShaped(string $ident): bool
    {
        return (bool) preg_match('/^[A-Z0-9]{4}$/', $ident);
    }

    /**
     * @return list<string>
     */
    public static function icaoTokens(string $title): array
    {
        preg_match_all('/\b[A-Z0-9]{4}\b/u', $title, $tokens);

        return array_values(array_unique($tokens[0]));
    }

    /**
     * Match a scenery to an airport: an explicit code first, then an ICAO-looking title token near
     * the scenery's coordinates (rejects words like PEAK), then simply the nearest airport.
     * Without coordinates only a title naming exactly one airport, in capitals, is trusted.
     * "Close to ENBR" names a neighbour, so with such wording the title only counts at the airport itself.
     *
     * @return array{id: int, icao: string}|null
     */
    public static function resolve(?string $code, string $title, ?float $lat, ?float $lon, array $index): ?array
    {
        $byIcao = $index['byIcao'];

        $code = strtoupper(trim((string) $code));
        if ($code !== '' && isset($byIcao[$code])) {
            return ['id' => $byIcao[$code][0], 'icao' => $code];
        }

        $namesNeighbour = (bool) preg_match('/\b(near(by)?|(close|next) to)\b/i', $title);

        if ($lat === null || $lon === null) {
            if ($namesNeighbour) {
                return null;
            }
            $named = array_values(array_filter(self::icaoTokens($title), fn ($token) => isset($byIcao[$token])));

            return count($named) === 1 ? ['id' => $byIcao[$named[0]][0], 'icao' => $named[0]] : null;
        }

        $best = null;
        $titleRadiusNm = $namesNeighbour ? self::NEAREST_RADIUS_NM : self::TITLE_RADIUS_NM;
        foreach (self::icaoTokens(mb_strtoupper($title)) as $token) {
            if (! isset($byIcao[$token])) {
                continue;
            }
            $distance = self::distanceNm($lat, $lon, $byIcao[$token][1], $byIcao[$token][2]);
            if ($distance <= $titleRadiusNm && ($best === null || $distance < $best[1])) {
                $best = [$token, $distance];
            }
        }

        if ($best === null) {
            // Nearest ICAO-shaped ident first, so a heliport or local strip id can't steal a real airport
            $nearest = [true => null, false => null];
            $cellLat = floor($lat);
            $cellLon = floor($lon);
            for ($dLat = -1; $dLat <= 1; $dLat++) {
                for ($dLon = -1; $dLon <= 1; $dLon++) {
                    foreach ($index['grid'][self::gridKey($cellLat + $dLat, $cellLon + $dLon)] ?? [] as $icao) {
                        $tier = $byIcao[$icao][3];
                        $distance = self::distanceNm($lat, $lon, $byIcao[$icao][1], $byIcao[$icao][2]);
                        if ($distance <= self::NEAREST_RADIUS_NM && ($nearest[$tier] === null || $distance < $nearest[$tier][1])) {
                            $nearest[$tier] = [$icao, $distance];
                        }
                    }
                }
            }
            $best = $nearest[true] ?? $nearest[false];
        }

        return $best ? ['id' => $byIcao[$best[0]][0], 'icao' => $best[0]] : null;
    }

    /**
     * Equirectangular approximation — accurate to well under 1% at the few-nm radii it's used for.
     */
    public static function distanceNm(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $dLon = fmod($lon2 - $lon1 + 540, 360) - 180;
        $x = $dLon * cos(deg2rad(($lat1 + $lat2) / 2));

        return sqrt($x ** 2 + ($lat2 - $lat1) ** 2) * 60;
    }

    private static function gridKey(float $cellLat, float $cellLon): string
    {
        // Wrap so cells either side of the antimeridian are neighbours
        $cellLon = fmod($cellLon + 180 + 360, 360) - 180;

        return (int) $cellLat . ':' . (int) $cellLon;
    }
}
