# Where2Fly web: API changes for the EFBX app

Baseline: `main` at `76793d0` (release 3.1.8). Branch from there (e.g. `feat/api-app`), **not** from `feat/app`, which is ~60 commits ahead (Inertia shell) and not ready to ship. Everything below is additive and must not change the website's behaviour.

## Mission

Where2Fly becomes an app in EFBX (an electronic flight bag for MSFS, https://efbx.io). The app is a standalone JavaScript client, built in its own repo, that talks only to the public Where2Fly API. Its first version covers:

- **Search + map** (arrival and departure suggestions) with a precipitation layer.
- **Top List.**
- An **airport card** (METAR/TAF, runways, score icons).

The website stays as it is. This repo's job is to **enrich the existing public API just enough** for that client, without a new API version and without stack changes. A versioned `/api/v1`, shared frontend components and scenery come later, once the client has proven what it needs.

Not exposed, now or later: flights, airlines and routes (data provider terms, see `API.md`), user accounts and lists.

## What the API has today (at 76793d0)

| Route | Auth | Returns |
| --- | --- | --- |
| `GET /api/top` | none (`ApiToken` skips it) | `AirportResource[]`, params `continent`, `limit` |
| `POST /api/top` | bearer key | same, with `whitelist` |
| `POST /api/search` | bearer key | `{ departure, arrivals }`: the anchor as `AirportResource`, suggestions as `SuggestedAirportResource[]` |
| `POST /api/airport`, `/api/mapdata/icao`, `/api/scenery`, `/api/flights` | none, session/CSRF-oriented, used by the site's map | not for the app |

- `AirportResource`: name, icao, iata, continent, country, region, metar, taf, longestRwyFt, scores (reason, data, source, valid_from, valid_to).
- `SuggestedAirportResource` adds airtime, distanceNm, isAirforcebase, hasAirlineService, forecastSource.
- `ApiToken` matches the key against the caller IP, or `*`, then writes an `ApiLog` row per call. `bootstrap/app.php` throttles the API group at `50,1` per IP. `config/cors.php` allows `*` origins and headers on `api/*`, with no credentials.

### Gaps for the app

1. **No coordinates.** The map can't place any airport. This is the blocker.
2. **No airport type.** Marker size and clustering use `type` (`small_airport`/`medium_airport`/`large_airport`).
3. **Score icons are HTML-only.** `App\View\Components\ScoreIcon` builds the icon, uncertainty, ATC facility dots and tooltip lines (pre-escaped HTML with `<b>` headers) for Blade. The API only has raw `scores`, so a client would have to re-implement the ATC/booking/tooltip logic.
4. **The search response is awkward.** When the anchor is an arrival, `departure` holds the suggestions list and `arrivals` the single anchor. There is no explicit direction and no rank.
5. **`/api/top` lacks the site's options:** `aircraft` (defaults to `JM`, `all` disables) and `exclude`, both already supported by `AirportScore::getTopAirports()`. The `continent` rule `in:["AF","AS",...]` is very likely wrong, because Laravel's `in:` takes a comma list. There is no test for it.
6. **No airport detail endpoint without session semantics.** `/api/airport` takes DB ids and returns airlines and user lists.
7. **No endpoint for the form's option lists.** `SearchController::getDestinationInputs()`, `AircraftHelper::TYPES` and `ScoreHelper::TYPES` only reach Blade.

## Changes

### 1. `AirportResource`: coordinates, type, score icons
Add these fields; existing ones stay unchanged:

```jsonc
{
  "lat": 60.19, "lon": 11.10,          // $this->coordinates->latitude / longitude
  "type": "large_airport",
  "elevationFt": 681,
  "scoreIcons": [ /* see 2 */ ]
}
```

`SuggestedAirportResource` additionally gets `rank` (1-based position in the response) and `scoreCount`.

### 2. Structured score icons
Refactor `App\View\Components\ScoreIcon` so its data is available without rendering:
- Add `toArray()` (or a small `ScoreIconData` value object the component wraps). The Blade view keeps rendering from the same object, so the site and the API can't diverge.
- Keep the tooltip as structured data, not HTML. The client escapes it itself.

```jsonc
{
  "reason": "VATSIM_ATC",
  "icon": "fa-tower-control",          // ScoreHelper::TYPES
  "label": "VATSIM ATC",
  "uncertain": false,                   // AirportScore::isUncertain(), fades the icon
  "probability": null,                  // e.g. 30 for PROB30
  "tempo": false,
  "facilities": ["TWR", "APP"],         // Airport::atcFacilities(), the coloured dots
  "sections": [
    { "title": null, "lines": ["VATSIM ATC"] },
    { "title": "Online", "lines": ["Tower online for 1h 20m"] },
    { "title": "Bookings on arrival", "lines": ["APP 14:00-16:00z"] }
  ],
  "highlighted": false
}
```

Use the same `bookingsLabel` rules the Blade pages use ("Bookings on arrival"/"on departure" in search, "Bookings" in Top).

### 3. `POST /api/search`: explicit meta, `data` unchanged
Leave `data.departure`/`data.arrivals` exactly as they are, for existing integrators. Add top-level `meta`:

```jsonc
"meta": {
  "anchor": "ENGM",
  "anchorRole": "departure",            // the role of the anchor airport
  "suggestionRole": "arrival",
  "generatedAt": "2026-12-10T12:00:00Z",
  "noInterestingScores": false          // the site's "no matching conditions" hint
}
```

- Validation stays as is. `destinationWithRoutesOnly` and `arrivalWhitelist` keep working for existing clients. The app simply won't send them.
- Score windowing is unchanged: arrival suggestions are matched at their ETA, departure suggestions and the anchor at `now()`. `forecastSource` on each suggestion is what tells the client which applied.

### 4. `GET /api/top` and `POST /api/top`
- Fix the `continent` rule: `Rule::in(array_keys(TopController::CONTINENTS))` or `in:AF,AS,EU,NA,OC,SA`. Add a test per continent.
- Add `aircraft` (`GA`…`JXL` or `all`, default `JM`, mirrored from the web `TopController::index`) and `exclude` (score reason), passed to `getTopAirports($continent, $whitelist, $limit, $exclude, $aircraft)`.
- Add `rank` to each item. Coordinates, type and `scoreIcons` come through the resource change.
- The cache key already includes `exclude` and `aircraft`, so caching is unaffected.

### 5. New: `GET /api/config`
Static option lists so the client never hardcodes them. Cache them, e.g. `Cache-Control: public, max-age=3600`.

```jsonc
{
  "continents": { "AF": "Africa", ... },               // TopController::CONTINENTS
  "destinations": { ... },                              // SearchController::getDestinationInputs()
  "aircraftTypes": { "JM": { "name": "...", "description": "..." }, ... },  // AircraftHelper::TYPES
  "scoreTypes": { "METAR_WINDY": { "icon": "fa-windsock", "desc": "Windy" }, ... }, // ScoreHelper::TYPES
  "defaults": { "airtimeMin": 0, "airtimeMax": 24, "elevationMin": -2000, "elevationMax": 18000, "rwyLengthMin": 0, "rwyLengthMax": 17000, "temperatureMin": -60, "temperatureMax": 60 }
}
```

Move `getDestinationInputs()` out of the web controller into a helper, for example `CountryHelper` or a new `SearchOptionsHelper`, so both controllers share it.

### 6. New: `GET /api/airports/{icao}`
This feeds the airport card. Fields: `AirportResource` + `runways` (open, with length, both idents, surface and lights, using the filter in `MapController::getAirport`) + `notable` (description, source, tags via `MapHelper::getNotableCategories`).

- Score icons are windowed at `now()`.
- No airlines, flights or lists.
- ICAO or `local_code` lookup, as search does. Return 404 JSON when not found.

### 7. New: `GET /api/airports?q=`
Autocomplete for the search form: ICAO, IATA, local code and name prefix. Return at most 10 open airports, each with `icao`, `iata`, `name`, `country`, `lat`, `lon`, `type`.

### 8. Access for the app
- **Key:** create one `api_keys` row for the app with `ip_address = '*'`. Each user's request comes from their own device, so IP binding can't work. The key will be readable in the client bundle. Treat it as an identifier, not a secret.
- **Routes:** put the new GET routes (`/config`, `/airports/...`) inside the `api-token` group. `/api/top` GET stays open as today.
- **Limits:** the global `throttleApi('50,1')` per IP stays. Add a per-key limiter for the app key (`RateLimiter::for('api-key', ...)`, by key id), stricter for `/api/search`, so one misbehaving client can't hurt the site. Keep a kill switch: `api_keys.disabled` already returns 403.
- **Identification:** accept an optional `X-W2F-Client: efbx/1.0.0` header and store it in `ApiLog` (new nullable `client` column, own migration `add_client_to_api_logs_table`). That shows app versions and lets us block a broken build.
- **`ApiLog` growth:** every app call writes a row. Add pruning, for example `Prunable` with 90 days, unless something already prunes it.
- **CORS:** the current config (`*` origins and headers, no credentials) already allows `Authorization` from a foreign origin. Verify with a real browser preflight from another origin, and don't tighten it. EFBX serves local apps from an origin we can't predict.

### 9. Tests (`tests/Feature/ApiTest.php`, new `ApiAirportTest.php`)
- Resources: `lat`/`lon`/`type`/`scoreIcons` present on top, search anchor and suggestions. `scoreIcons` shape, including facilities and sections for a `VATSIM_ATC` row with online and booked positions.
- `meta.anchorRole`/`suggestionRole` for both search directions. Existing `data` keys are unchanged.
- Top: every continent accepted, invalid rejected, `aircraft` and `exclude` applied, `rank` order.
- Airport: runways filtered, no `airlines` or `lists` keys, 404 for unknown.
- Config: keys present.
- Autocomplete: prefix match and limit.
- A `*` key works from any IP. A disabled key gets 403. The per-key limit returns 429.
- Fixtures follow the CLAUDE.md rules: new `airport_scores` rows need `source`/`valid_from`/`valid_to`. `TestAirportSeeder`'s wide windows are fine here.
- Website regression: existing Feature tests that render the Blade `score-icon` must pass unchanged.

### 10. Docs
- `API.md`: new fields, `meta`, `/api/config`, `/api/airports`, the `aircraft`/`exclude` params, rate limits and `X-W2F-Client`. Keep "Powered by Where2Fly" and the no-flights statement.
- Conventional commits (`feat(api): ...`), so release-please writes the changelog.

## Out of scope here
- Scenery endpoints. The next iteration; `/api/scenery` writes to the DB and calls FSAddonCompare synchronously, which needs a cached read path first.
- `/api/v1`, embed-client table, origin allowlists, shared React components, hosting the client bundle.
- Anything from `feat/app`. When that branch merges, `App\View\Components\ScoreIcon` maps onto its `App\View\ScoreIcon`/`AirportPresenter::scoreIcons()`. Keep the JSON shape from section 2 and adapt the implementation then.

## Done when
- The EFBX client can render search results, Top List and the airport card on a map with only these endpoints and one key.
- The website looks and behaves the same, and all existing tests pass.
- `API.md` documents every new field.
