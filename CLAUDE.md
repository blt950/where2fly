# Where2Fly

Flight destination finder: given a departure or arrival airport, suggests nearby destinations filtered/scored by weather (METAR) and VATSIM network activity.

## Tech stack

- **Backend:** Laravel 13, PHP 8.5, MySQL 8.4 (Oracle client, see Dockerfile), Sentry, `laravel-eloquent-spatial` for geo queries.
- **Frontend:** Inertia 3 + React 19. Every page runs inside one persistent shell, and `inertia.blade.php` is the only layout. The map is MapLibre GL (WebGL2) on CARTO basemap tiles.
- **Frontend layout:** `resources/js/pages` (Inertia pages), `resources/js/components/{shell,map,form,context,host,ui,utils}`, the card components in `resources/js/components`.
- **Text pages** (changelog, privacy policy, API docs, about) are Blade partials in `resources/views/content`, which `ContentController` renders to HTML for `pages/Content.jsx`. Edit them there.

Consult the `laravel-13` skill for Laravel 13-specific API/behavior questions (post-dates training data), and the `run-where2fly` skill to build/run the app, take screenshots, or run the tests.

Use the `vatsim-apis` skill only when writing or debugging code that fetches from VATSIM's APIs, or when fetching live data from them; other VATSIM-related work (scoring, UI, text) doesn't need it. It isn't in this repo: it syncs from the maintainer's claude.ai account (My Uploads), so update it there. Without it, the docs are at https://vatsim.dev.

## The shell

The website's entry point is `inertia.jsx` (`boot.js` is what it needs before React), the efbX app's is `efbx.jsx`; both call `startApp` in `app.jsx`. `components/shell/AppShell` is a persistent layout that owns the map, so the map survives visits.

**What a page declares**, as static properties:
- `Page.mapScene(props)`: its map (shape and defaults in `map/mapScene.js`). A scene with different content replaces the whole map state; an identical one (e.g. after Back) leaves the map and camera alone.
- `Page.keepsMap`: leave the map as the previous page had it.
- `Page.wide`: the main content goes in a panel over the map area on wide screens (`shell/WidePanel.jsx`).
- `Page.drawer`: where the drawer rests on the compact layout. `'full'` for pages to read or fill in, `'keep'` for results, half otherwise. Pages sharing a `Page.drawerGroup` leave it where it is.

**Decided in PHP, laid out in React:** `NavigationHelper` (links, icons, active state, badges), `AlertHelper` and `MapHintHelper` are shared as `nav`, `alerts` and `mapHint`. Add or change a link in the helper, not in a component; its `shell` flag says whether it's a client-side visit.

**Selected airport and cards**
- The selection is the `?airport=` query param (`shell/selection.js`), and the map follows the URL. The scenery contribution form takes `?icao=` instead, as `?airport=` would select it on the map.
- Opening a card pushes a history entry, switching airports replaces it, and closing steps back off it (or replaces a card that came with the URL), so Back never lands on a dead entry. Stepping between a page and its card is restored in place (`restoreSelectionInPlace`, a `popstate` listener added before Inertia's), because Inertia's own restore remounts the page and drops what was typed.
- `CardHost` decides which cards show. Selecting an airport loads its sceneries up front for the count, and on the compact layout a route's flights too; the cards share those requests through `utils/useCachedPost.jsx` (five-minute expiry).
- In a drawer tab (`inTab`), each card leaves out what the tabs cover in its own JSX, not through shell CSS. An empty Scenery card still opens (it has "Add missing scenery"); an empty Flights tab doesn't.
- Esc closes the nearest card (`utils/useEscape`), except while a field, an open menu or the map controls have focus.

**Compact layout** (below `xl`, 1200px, `body.shell-compact`, styles in `shell.scss`)
- The map fills the screen, `<main>` becomes a draggable drawer (`shell/Drawer.jsx`, `useDrawerGestures.jsx`, `useDrawerStop.jsx`, `drawerStops.js`), and a bottom nav replaces the header links. A phone on its side docks the drawer left, with the nav as a rail (`body.shell-side`).
- The DOM tree is the same in both layouts, so crossing the breakpoint never remounts the map.
- Anything that moves the camera reads `useMapLayout().getInsets()` at that moment: `paddingFor` for fits, `offsetFor` for pans. Dragging the drawer never moves the camera.
- An on-screen keyboard sets `body.keyboard-open` (`keyboard.js`), and the bottom nav steps aside.

**Errors**
- They render as `pages/Error.jsx` inside the shell (`bootstrap/app.php`): 403/404/429 always, 500/503 unless debugging. The plain Blade view is the fallback when that fails too. JSON callers and file-like paths get the plain response.
- A rate-limited form or an expired session (419) goes back with its input and an alert. The limits are in `AppServiceProvider::configureRateLimits()`; Cloudflare has its own in front.
- To reproduce a 419, use curl: Laravel 13 accepts any request marked `Sec-Fetch-Site: same-origin` without checking the token.

**Requests, analytics, tooltips**
- React requests go through `utils/http.js` (`getJson`/`postJson`/`reportError`), or `useCachedPost` when cards share one response.
- Interactions go through `utils/metrics.js`. Page views are umami's own; `resources/js/tracking/beforeSend.js` strips `?airport=`, masks ids and tokens, and drops repeats. Back/Forward are deliberately no page views.
- Shared props restored from history are stale: `shell/historyRestore.js` strips their flash messages and reloads them when the account changed.
- For a tooltip, only mark the element with `data-bs-toggle="tooltip"`; one delegated Bootstrap tooltip does the rest.

## The map (MapLibre GL)

**Component convention:** `MapProvider` owns the `maplibregl.Map` and hands it down through `MapGLContext`; every child renders `null` and does its work in effects. One component owns one source and its layer; use `useMapLayer` from `map/mapLayers.js` rather than hand-rolling `addSource`/`addLayer`/teardown. Layer ids that cross modules live in `mapConfig.js` and `utils/airportLayerSpec.js`, and overlays stack against them via `beneath()`: a rename that misses one gives wrong z-ordering, never an error. The focused airport also has its own unclustered source (`map/MapFocusAirport.jsx`), so it stays visible inside a cluster.

**Gotchas** (each cost real debugging time):

- **`setWorkerUrl` is mandatory.** MapLibre v6 resolves its worker relative to `import.meta.url`, which after bundling is a 404 Vite never emits. The failure is silent: no error event, black canvas, zero tile requests. `MapProvider` fixes it with Vite's `?worker&url`.
- **v6 has no default export** — namespace imports (`import * as maplibregl`) throughout.
- **Glyphs are committed**, under `public/fonts/`, because CARTO's glyph server only carries Open Sans / Roboto / Noto. Regenerate only when the typeface changes: `npm install --no-save fontnik && node scripts/build-glyphs.mjs` (fontnik is native and deliberately not a devDependency, so it can't break CI).
- **Style swaps remount every child.** Changing theme calls `setStyle`, which fires `style.load` and bumps `styleEpoch`; children are keyed on it and re-add their sources and layers. Glyphs, projection, sky and paint overrides aren't reapplied after load: the constructor's `transformStyle` (`themedStyle` in `mapConfig.js`), which `setStyle` reuses, writes them into every style JSON before MapLibre commits it.
- **`localStorage` throws outright** where a browser blocks site data, and the map reads it during render — always go through `utils/storage.js`, never `localStorage` directly.
- **Reduced motion:** MapLibre turns `flyTo` into a synchronous `jumpTo`, which fires `moveend` *inside* the call — register listeners before flying, not after. Own animations (the route reveal, the radar ping) need their own `prefers-reduced-motion` path.
- **Nothing composited over the drawer**: in the compact layout, `position: sticky` and Popper-positioned (transformed) menus over the drawer were composited as solid black blocks across the map canvas (seen in Chromium). Use non-sticky layouts there, and `ui/Dropdown` (static display, no Popper) for every menu that can sit in the drawer.
- **`overflow: clip`, not hidden, on the compact shell**: `scrollIntoView` scrolls `overflow: hidden` ancestors too, which slid the whole map out of its frame.
- **Tile providers are third parties** your browser talks to directly (CARTO always; Tilezen DEM and RainViewer when terrain/precipitation are on). `resources/views/content/privacy.blade.php` lists them — keep it in step when adding a source.

## The efbX app (`efbx/`)

The efbX app (an EFB, sdk.efbx.io) is this website: the same Inertia pages and controllers, running on efbX's origin inside its frame. There is no second set of screens; a change to a page is a change to both. How to run and package it is in the root `README.md`.

Two folders share the name: `efbx/` is what efbX installs (the loader, efbX's template, the packaging script, the fake efbX), and `resources/js/efbx/` is the app's own client code, served by our site.

- **Start:** efbX opens `efbx/main.html`, which fetches `/efbx/boot` (`EfbxBootController`: build version, script, Ziggy routes, Sentry and umami settings) and imports `resources/js/efbx.jsx` from our site. That reads the saved token and preferences, sets the host, fetches the first page as Inertia JSON, and calls `startApp`.
- **Addresses:** the pages think they run on our site. Ziggy and the server's links give URLs on the frame's own origin, and `resources/js/efbx/transport.js` turns them into requests to the site, for Inertia and `utils/http.js` alike. So server-sent hrefs must be relative (`route(…, absolute: false)`), unless they are meant to leave the app (QR codes), and requests to our site never use bare `fetch`.
- **In React, anything that differs goes through the host** (`components/host/host.js`, the website's behaviour by default; `efbx.jsx` sets efbX's): files under `public/` (`assetUrl`, never a bare `/img/…`), requests, storage, the map worker, reloads, the aircraft's position (`MapOwnAircraft`), pausing in the background. To show something on one side only, check `getHost().name` (`web` or `efbx`), as `ListForm` does. Only `resources/js/efbx/shell.js` reads `window.top`. Links to tools that efbX has its own app for (SimBrief, Windy, Navigraph) are a `ui/ToolLink`, which opens that app through the host's `openApp`.
- **In PHP, ask `EfbxClient::sent($request)`**, as `LoginController` and `UserController` do.
- **Requests:** no cookies cross origins. `X-W2F-App` marks the app, a Sanctum Bearer token says who the user is (`EfbxClient` middleware, so `Auth` works as usual), and the session (flash, errors, old input, CSRF token; never a login) travels in `X-W2F-Session` (`EfbxSession`), under an id the app picks at start, so that redirects the browser follows by itself stay in the same session. `X-W2F-Page` stands in for the referer, for `back()`.
- **CORS is open to every origin on purpose** (`config/cors.php`, and `public/.htaccess` for static files), which is safe only while `supports_credentials` is `false`.
- **Sign-in** is a device code: `EfbxConnect` shows it and polls (`useDeviceCode`, `EfbxDeviceController`), the user approves it on the website at `/connect` (`ConnectController`), and `/account` lists the devices. Tokens have a web login's rights and end after 90 unused days (`User::TOKEN_IDLE_DAYS`, `cleanup:efbx-tokens`). Turnstile works only on our own domain, so the login QR code also leads to registering, and password resets show the website's address (`EfbxContinue`).
- **Storage:** efbX's private store holds the token and the preferences. `utils/storage.js` reads them synchronously from a copy (`resources/js/efbx/preferences.js`).
- **Statistics:** umami under the website's own ID, told apart by the hostname `efbx` (filter on it; umami saves performance rows without one), Sentry tagged `client: efbx`. Both strip the page's origin, which can be an address on the user's own network.
- **Not the same app:** the one published before this sends `X-W2F-Client` and uses `/api/config`, `/api/airports*` and the `api-token:efbx` key type. Leave those alone until it is out of use.
- **Old loaders live on** for a few weeks after a new zip (efbX updates apps when they restart). The site must keep supporting them: `/efbx/boot` with its `script`, `window.W2F_EFBX` (`site`, `boot`, `started`), and the `.w2f-splash` the app removes.
- **efbX's quirks:** the iPad runs on plain HTTP (no secure-context APIs) and says it's a Mac. A closed app always restarts from `main.html`. In DevEnv the app runs from `efbx_dev_<name>` while `config.json` has only `<name>`, and the private store answers `app_not_installed` for the latter, so `openStore` tries both.
- **Try and test it:** `npm run efbx:dev` after `npm run build` is a fake efbX on port 5600, cross-origin like the real one. Tests are `tests/Feature/EfbxAppTest.php` and `resources/js/__tests__/efbx*`. The real `efbx/json/config.json` stays out of git: the repo is public, and it holds a private DevEnv folder name.

## Architecture: scoring & search

**Data ingestion** (`update:data` at `:05`/`:35` in `routes/console.php` → `fetch:metars`, `fetch:tafs`, `fetch:vatsim`; `fetch:bookings` separately every 30 min): METARs and TAFs come from the aviationweather.gov bulk cache files (`{metars,tafs}.cache.xml.gz` — download, gunzip, parse, delete; see `AviationWeatherHelper`), never per-airport API calls. Stored METAR text starts at the time group (`040720Z ...`) — the report-type token and station id are stripped on ingest. TAFs are two tables: `tafs` (one row per airport — the document's raw text, `issued_at` for change detection, validity) and `taf_forecasts` (one row per period, structured fields, ceiling pre-computed to a plain `ceiling_ft_agl` int — no JSON; `TafForecast` mirrors `Metar`'s condition-method names). `bookings` stores the next 24h of VATSIM ATC bookings (primary key = the API's own booking id, no local auto-increment) resolved to airports via `AirportCallsignHelper::resolveIcao()` (shared with `fetch:vatsim`; unresolvable/CTR/FSS/ATIS positions are dropped, never stored with a null FK).

**Sceneries** come from users and from the providers in `config/sceneries.php`, all in `app/Sceneries`. A provider implements `SceneryProvider` (its source name, link format, rate limit, and how to look up an airport), plus `SyncsCatalogue` if we keep a copy of its catalogue; everything specific to a site stays in its class in `Providers/`. The rest is shared: `SceneryLookup` asks every enabled provider at once when an airport is opened (`MapController::getScenery()`) and shows live offers with our own rows, `SceneryStore` is the only writer, `AirportMatcher` finds the airport.
- **Adding one:** a class, a line in the config (order decides who wins a duplicate), its key in `config/app.php`, the privacy/about pages if needed. A text id needs `source_reference_id` widened first. **Removing one:** clear its key, run `cleanup:scenery-source <source>` (deletes its rows), then delete the class and the config line.
- **Ownership:** `source` + `source_reference_id` say which provider a row belongs to, and a store never touches another provider's. Rows from the contribution form are `user_contribution` and never synced, whatever they link to; an admin's edit doesn't change the source. To hide a synced scenery, unpublish it: a deleted one is new to the next sync. The free flightsim.to rows from before the sync were handed to it by a migration.
- **FSAddonCompare** (paid and free) is asked every time, for live prices; its rows are only a fallback and are never removed.
- **flightsim.to** (free only) is a catalogue: an airport is searched at most once a day, the first page while the visitor waits and the rest deferred (Apache holds the connection meanwhile, so the response needs its `Content-Length`). It allows 60 searches a minute for the whole app: over our allowance, or after a 429, a search is dropped and logged, and visitors get what's stored. The search needs `q=<ICAO>`, since many creators leave the ICAO field empty (sometimes the string `"NULL"`), and its results lack `is_payware`.
- **Commands:** `fetch:scenery-updates` (daily) stores what changed in the last two days and rechecks the longest-unseen rows; only the API's own 404, an addon turning paid, or a title in `Flightsim::EXCLUDED_TITLES` (patches and other mods, never stored) deletes one, never an absence from a search. `--days=3650` is a full resync (about five minutes, set by the rate limit). The first run after that migration is `--days=3650 --recheck=5000`, which also removes the old rows whose addon is gone. An addon that can only be placed by the nearest airport is left to this command, since an airport lookup doesn't load them all. Trust the API over the website: the page of a deleted addon still answers 200.

**Scoring**: every `airport_scores` row is a tagged event (`reason`) with a confidence weight (`score`: 1.00 for certain signals, less for TEMPO/PROB periods, see `AirportScore::forecastWeight()`), a validity window (`valid_from`/`valid_to`) and a `source`.
- **Each fetch command owns its sources** and rebuilds only those: `fetch:metars` → `metar`; `fetch:vatsim` → `vatsim`/`event`/`logon_estimate`; `fetch:bookings` → `booking`; `fetch:tafs` → `taf`, incrementally, when a TAF's `issued_at` advances. There is no separate calc command.
- A new signal needs a `source`, a window, and a fetch command that owns its rebuild. Never reintroduce a blind full truncate.
- Bookings and logon estimates are *predicted* `VATSIM_ATC` rows. An event only gives `VATSIM_EVENT`, as it doesn't promise ATC.
- The weather checks shared by METARs and TAFs are in `WeatherScoreHelper::reasons()`. All TAF periods score; TEMPO/PROB rows carry `tempo`/`probability` in `data` for the badge, and a weight below 1 fades the icon.

**ETA matching**: score lookups are time-scoped by `AirportScore::coversEta()` (SQL). Its PHP twin, `coversEtaAt()`/`Airport::scoresAtEta()`, filters loaded collections: **keep the two in sync when changing matching rules**.
- `metar`, `taf`, `vatsim` and `logon_estimate` match when the window contains the ETA. `booking` and `event` also match up to 1h before the window (the pilot can leave later) but only 15min after it (the controller has signed off).
- A `metar` row matches regardless of its window when no TAF period covers the ETA.
- An unbooked controller is predicted to stay until `logon + 2h`. A session already past that gets a window that never matches, on purpose.
- `$metarOnlyWeather` (departure candidates leaving soon) ignores TAF rows and always trusts the current METAR.

**ETA in search**: arrival candidates each get an ETA computed in SQL from the distance (`CalculationHelper::forecastEtaSql()`); departure candidates are evaluated at the departure time. That is `now()`, unless the website's search sets `departureTime`, a UTC time of day without a date so that bookmarks keep working (`departureAt()`: its next occurrence, or now if under an hour ago). Up to an hour ahead the current METAR applies to departures; later than that, TAFs count (`departsSoon()`).

**Ranking and display**: `sortByScores` sums each reason's single best weight, so several sources for one reason never add up. `Airport::displayScores()` dedupes the same way. What an icon shows comes from `App\View\ScoreIcon`, which pages get through `App\View\AirportPresenter`; that logic belongs there, not in React.

**Search** (`SearchController` for the website, `API/SearchController` for the API): validate → resolve the anchor → chain query scopes on `Airport` → shuffle within score-count buckets and take 20 → `filterWithCriteria` (a collection macro for weather, temperature and elevation, which also narrows each candidate's scores to its ETA). The destination filters describe the *suggested* airports, never the anchor.

Most domain logic lives as query scopes on `Airport` (large file) plus `CalculationHelper` (aircraft range/bearing math). When extending search/scoring, prefer adding a new scope on `Airport` (or a new reason in the owning fetch command) over introducing a parallel filtering path.

## Console commands: hard-won gotchas

- **Memory**: PHP `memory_limit` is 256MB and `update:data` runs all fetch commands **in one process** (`$this->call()`). `Airport::all()` materializes ~80k full models (~220MB) — for icao→id lookup maps always `Airport::select('id', 'icao', ...)`. A command that passes standalone can still OOM composed; after touching any of these commands, verify with a full `php artisan update:data` run, not just the single command.
- **Bulk writes**: chunk `insert`/`upsert` payloads (`array_chunk(..., 500)`) — MySQL's prepared-statement placeholder limit (~65k) is easy to blow with thousands of rows × several columns.
- **Carbon 3**: singular units take no argument — `addHour(1)` is invalid, use `addHours($n)`.
- **AWC cache quirks** (encoded in `FetchMetars`/`FetchTafs`/`Taf` and their tests — read those before "fixing" parsing): `wind_dir_degrees` can be the literal `VRB`; both `METAR` and `SPECI` rows are valid observations; TAF sky cover uses `OVX` for obscured sky; visibility can be `6+`/`10+` ("at or above"); TAF amendment detection must key off `issue_time`, not `bulletin_time`.

## Testing

- PHPUnit only (`phpunit.xml`), suites: `tests/Unit`, `tests/Feature`.
- Tests run against a real MySQL database (`DB_DATABASE=where2fly_test`) — there's no sqlite/in-memory fallback, so a MySQL instance must be available.
- Use the `phpunit` to test the app. Invoke the `run-where2fly` where the unit test doesn't cover the case.
- `TestAirportSeeder` seeds `airport_scores` rows with deliberately wide validity windows (now−1h → now+30h) so filter/sort tests aren't sensitive to ETA windowing; tests that exercise the windowing itself (`ScorePredictionTest`) seed their own rows. New `airport_scores` fixtures must set `source`/`valid_from`/`valid_to` — they're NOT NULL.
- A test that acts as a second user calls `$this->flushSession()` first: `AuthenticateSession` signs out a session whose password hash belongs to someone else.
- A schema/seeder error makes the suite crawl (~15 min instead of ~30s: every failing test re-runs `migrate:fresh`) — if tests suddenly take forever, suspect the seeder before the tests.

## Code style

- Formatter is Laravel Pint (`pint.json`, `laravel` preset + a few custom rules). Run `./vendor/bin/pint` (or via the dev container) before committing PHP changes — don't hand-format to match the preset from memory.
- Comments: max 2 lines, no restating what the code already says. Explain the *why* (the non-obvious constraint, gotcha, or measurement) and cut the rest — that includes docblocks on tests and helpers.

## Migrations

- Keep the existing convention: one timestamped file per schema change, descriptive snake_case name (e.g. `add_feedback_votes_table`, `index_runways`), placed in `database/migrations/`. Don't bundle unrelated schema changes into a single migration.
