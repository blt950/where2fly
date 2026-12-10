## How to use
- By using this free API it's required that you've a `Powered by Where2Fly` text in near proximity of the data provided to the users of your service. The text should link to `https://where2fly.today`
- The authorisation token is a bearer token, used in a header like this `Authorization: Bearer <token>`
- Remember to add `Accept: application/json` header in all of your calls to get return in json format.

### Environments
- `https://qa.where2fly.today/` for **testing data** and quality assurance. Data in this environment is often static and rarely updated, so it's easier to debug your application. Do not share data from here to your users.
- `https://where2fly.today/` for **live** production data

### Access
To get access to the API, please contact Blt950 on Discord.

### Rate limits
- Every client IP may make 50 requests per minute across the API.
- Each key may additionally make 600 requests per minute in total, of which 120 may be `POST /api/search`. Keys for client apps that run on their users' own devices (prefixed `efbx-`) are exempt from the per-key limit, since every install shares the key; the per-IP limit still applies to each device.
- Above a limit you get `429 Too Many Requests` with a `Retry-After` header.

### Identifying your client
Optionally send `X-W2F-Client: <name>/<version>` (e.g. `X-W2F-Client: efbx/1.0.0`, max 64 characters). It is logged with each call, which lets us tell your app's versions apart, for example when a specific build misbehaves.

You may also send `X-W2F-Metadata: <value>` (max 255 characters), such as a random per-install id, so calls from one install can be told apart from another without the user signing in. It is logged as-is with each call and deleted with the log after 90 days. Leave it out or send it empty when you have nothing to send. Don't put personal data in it.

## Endpoints
### GET `/api/top`
Returns the top airports as on the website. Requires no token.

| Param | Required | Type | Description | Default value |
| --- | --- | --- | --- | --- |
| `continent` | No | string | Filter on continent: `AF`, `AS`, `EU`, `NA`, `OC` or `SA` | all |
| `aircraft` | No | string | Only airports with a runway long enough for this [aircraft type code](#available-aircraft-type-codes), or `all` to disable the filter | `JM` |
| `exclude` | No | string | `vatsim` ranks on weather only, ignoring VATSIM scores | null |
| `limit` | No | integer | Limit the number of results 1-30 | 10 |

> **Note:** `aircraft` defaults to `JM` like the website's Top List, so airports whose runways are too short for a narrow body are left out. Send `aircraft=all` for the previous, unfiltered behaviour.

Returns `{ "message": "Success", "data": [Airport] }`, each with a 1-based `rank`. See [Airport object](#airport-object).

### POST `/api/top`
Returns top airports with your provided whitelist
| Param | Required | Type | Description | Default value |
| --- | --- | --- | --- | --- |
| `whitelist` | Yes | array | Filter on selected airport ICAO codes | - |
| `aircraft` | No | string | As for `GET /api/top` | `JM` |
| `exclude` | No | string | As for `GET /api/top` | null |
| `limit` | No | integer | Limit the number of results 1-30 | 10 |

### POST `/api/search`
Returns airports matching your search query

| Param | Required | Type | Description | Default value |
| --- | --- | --- | --- | --- |
| `departure` | No* | string | Departure airport | random |
| `arrival` | No* | string | Arrival airport | random |
| `destinations` | Yes | array | Filter continent, countries and states. Described below | - |
| `codeletter` | Yes | string | Select aircraft type | - |
| `airtimeMin` | No | string | Minimum airtime | 0 |
| `airtimeMax` | No | string | Maximum airtime | 24 |
| `scores` | No | array* | Apply condition weather or ATC filters as described below | null |
| `metconditions` | No | string | Apply weather filters `IFR` or `VFR` | null |
| `destinationRunwayLights` | No | int* | Only show airports with runway lights | 0 |
| `destinationAirbases` | No | int* | Only show airports with airbases | -1 |
| `destinationAirportSize` | No | array | Only show airports with the selected size | airport_small, airport_medium, airport_large |
| `destinationFilter` | No | array | Filter destinations to your liking | null |
| `temperaturenMin` | No | string | Minimum temperature | -60 |
| `temperaturenMax` | No | string | Maximum temperature | 60 |
| `elevationMin` | No | string | Minimum airport elevation | -2000 |
| `elevationMax` | No | string | Maximum airport elevation | 18000 |
| `rwyLengthMin` | No | string | Minimum runway length | 0 |
| `rwyLengthMax` | No | string | Maximum runway length | 17000 |
| `limit` | No | integer | Limit the number of results 0-30 | 10 |

*=Fill at most one of these. Leave the airport blank to get a random one:

- Send neither (or `"departure": ""`) for a random departure airport with arrival suggestions.
- Send `"arrival": ""` for a random arrival airport with departure suggestions.

The picked airport is in `meta.anchor`. If no airport has any suggestion matching your filters, the response is `404`.

#### Response
```jsonc
{
  "message": "Success",
  "data": {
    "departure": { /* Airport, or [SuggestedAirport] when you searched by arrival */ },
    "arrivals": [ /* SuggestedAirport, or the Airport when you searched by arrival */ ]
  },
  "meta": {
    "anchor": "ENGM",               // the airport you searched from, or the randomly picked one
    "randomAnchor": false,          // true when you left the airport blank
    "anchorRole": "departure",      // its role: departure or arrival
    "suggestionRole": "arrival",    // the role of the suggested airports
    "generatedAt": "2026-12-10T12:00:00Z",
    "noInterestingScores": false    // true when none of the suggestions has any weather or ATC score
  }
}
```

Read `meta.anchorRole` rather than inferring the direction from the shape of `data`. The suggestions' scores apply at their estimated time of arrival when they are arrivals, and at the current time when they are departures; each suggestion's `forecastSource` (`metar` or `taf`) tells which weather report was used.

A **SuggestedAirport** is an [Airport object](#airport-object) plus:

| Field | Type | Description |
| --- | --- | --- |
| `rank` | integer | 1-based position in the response |
| `scoreCount` | integer | The score the ranking used |
| `airtime` | number | Estimated airtime in hours |
| `distanceNm` | number | Distance to the searched airport |
| `isAirforcebase` | boolean | |
| `hasAirlineService` | boolean | |
| `forecastSource` | string | `metar` or `taf` |

#### Regarding array* and int*
These parameters should be supplied with an int value standalone or within an array:
- `-1` = Exclude
- `0` = Neutral
- `1` = Must be present

Example: `scores[METAR_WINDY] = -1` to exclude all windy airports, or `destinationRunwayLights=1` to only show airports with runway lights.

#### Airport Sizes Array
The airport sizes array should contain one or more of the following values:
- `airport_small`
- `airport_medium`
- `airport_large`

#### What about airlines and routes?
Due to the terms of service of the data provider, this won't be available for further distribution through the Where2Fly API.

### GET `/api/airports/{icao}`
Returns one airport for an airport card: the [Airport object](#airport-object), with scores applicable right now, plus its runways and notable information. Accepts an ICAO or local code. Returns `404` with `{ "message": "Airport not found" }` for an unknown airport.

```jsonc
{
  "message": "Success",
  "data": {
    /* ...Airport object... */
    "runways": [
      { "leIdent": "01L", "heIdent": "19R", "lengthFt": 11811, "widthFt": 148, "surface": "ASP", "lighted": true }
    ],
    "notable": {                       // null when the airport isn't notable
      "description": "...",
      "source": "https://...",
      "tags": [{ "icon": "fa-mountains", "name": "Mountainous" }]
    }
  }
}
```

Only open runways with a known length and both idents are listed, longest first.

### GET `/api/airports?q=`
Autocomplete for airport inputs. Matches the start of the ICAO, IATA or local code, or of the airport name, and returns at most 10 open airports, exact code matches first, then larger airports first.

| Param | Required | Type | Description |
| --- | --- | --- | --- |
| `q` | Yes | string | 2-64 characters |

Each item: `icao`, `iata`, `name`, `country`, `lat`, `lon`, `type`.

### GET `/api/config`
The option lists the search and top endpoints accept, so your client doesn't need to hardcode them. The response may be cached for an hour.

| Field | Description |
| --- | --- |
| `continents` | Continent code → name |
| `destinations` | The website's destination picker: `Anywhere`, `Domestic`, `Continents` (`C-EU` …), `Countries` (`NO` …) and `US States` (`US-CA` …) |
| `aircraftTypes` | Aircraft type code → `{ name, description }` |
| `scoreTypes` | Score reason → `{ icon, desc }` (Font Awesome icon class and label) |
| `defaults` | The search's default ranges: `airtimeMin`/`Max`, `elevationMin`/`Max`, `rwyLengthMin`/`Max`, `temperatureMin`/`Max` |

## Airport object

| Field | Type | Description |
| --- | --- | --- |
| `name`, `icao`, `iata` | string | `iata` may be null |
| `continent`, `country`, `region` | string | Continent code, ISO country and ISO region code |
| `lat`, `lon` | number | Coordinates (WGS84) |
| `type` | string | `small_airport`, `medium_airport`, `large_airport` or `seaplane_base` |
| `elevationFt` | integer | |
| `metar`, `taf` | string | Raw report text, may be null |
| `longestRwyFt` | integer | |
| `scores` | array | Raw score rows: `reason`, `data`, `source`, `valid_from`, `valid_to` |
| `scoreIcons` | array | The same scores, ready to render as on the website (below) |

### Score icons
Each entry of `scoreIcons` describes one icon as the website draws it:

```jsonc
{
  "reason": "VATSIM_ATC",
  "icon": "fa-tower-control",          // Font Awesome icon class
  "label": "VATSIM ATC",
  "uncertain": false,                   // an uncertain forecast (TEMPO/PROB): render the icon faded
  "probability": null,                  // e.g. 30 for a PROB30 forecast
  "tempo": false,                       // a temporary (TEMPO) forecast condition
  "facilities": ["TWR", "APP"],         // VATSIM_ATC only: controller positions online or booked, ground to air
  "sections": [                         // tooltip content, plain text: escape it before rendering as HTML
    { "title": null, "lines": ["VATSIM ATC"] },
    { "title": "Online", "lines": ["TWR online for 1h 20m"] },
    { "title": "Bookings on arrival", "lines": ["APP 14:00z - 16:00z"] }
  ],
  "highlighted": false                  // a score your search required (scores[REASON] = 1)
}
```

## Data types

### Available scores

- `METAR_WINDY`
- `METAR_GUSTS`
- `METAR_CROSSWIND`
- `METAR_SIGHT`
- `METAR_RVR`
- `METAR_CEILING`
- `METAR_FOGGY`
- `METAR_HEAVY_RAIN`
- `METAR_HEAVY_SNOW`
- `METAR_THUNDERSTORM`
- `VATSIM_ATC`
- `VATSIM_EVENT`
- `VATSIM_POPULAR`

### Available destinations

You may filter on continents, countries and/or US states. If you send no values, all destinations will be included. The input array should be formated like this and all entries as array of strings:

```
"destinations": {
    "continents": null,
    "countries": ["NL", "DE"],
    "states": null
}
```

#### Continents
- `AF` - Africa
- `AS` - Asia
- `EU` - Europe
- `NA` - North America
- `OC` - Oceania
- `SA` - South America

#### Countries
Use two letter ISO 3166-1 alpha-2 country codes. E.g. `NL` for the Netherlands, `US` for the United States, etc.

To  only search for domestic flights write `Domestic` **as string** in this field.

#### US States
Use two letter US state codes with a `US-` prefix. E.g. `US-CA` for California, `US-NY` for New York, etc.

### Available aircraft type codes
This is used to calculate airtime and find compatible airports. Select the aircraft closest to what the user wants to fly.
- `GA` - C172/PA28/C182 etc. - Light GA
- `GAT` - Bonanza/Baron/Caravan etc. - Turbo GA
- `GTP` - TBM/PC-12/King Air etc. - Heavy Turboprop
- `JS` - CRJ/E145/PC-24 etc. - Regional Jet
- `JM` - B737/A320/E190 etc. - Narrow Body
- `JML` - B757/B767 etc. - Mid Wide Body
- `JL` - B777/B787/A350 etc. - Large Wide Body
- `JXL` - B747/A380 etc. - Super Heavy
