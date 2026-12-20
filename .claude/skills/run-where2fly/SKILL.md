---
name: run-where2fly
description: Build, run, and drive Where2Fly (Laravel + React flight-destination finder), on the web or as the efbX app. Use when asked to start the app, take a screenshot of it, run its PHP or JavaScript tests, or interact with the running search/map UI.
---

Where2Fly is a Laravel app. Every page is an Inertia + React page in a
persistent shell with a MapLibre map (admin and the scenery forms included).
Drive it with a headless Chromium session through
`.claude/skills/run-where2fly/driver.mjs`, a small Playwright REPL built for
this skill. All paths below are relative to the repo root (`/app`).

## Prerequisites

PHP 8.5, Node 26, the MySQL client, and the Composer and npm dependencies are
already installed in this container. The driver needs Playwright and a headless
Chromium, installed once inside the skill directory:

```bash
cd .claude/skills/run-where2fly
npm install                                   # installs playwright (see package.json)
npx playwright install --with-deps chromium   # ~300MB download, one-time
```

The repo has a working `.env`, and a MySQL server at `host.docker.internal`
holds the `where2fly` (dev) and `where2fly_test` databases. If
`php artisan migrate:status` shows pending migrations, run `php artisan migrate`.

## Run

**Apache already serves the app at `http://127.0.0.1/`** (port 8080 on the
host), from the working tree and the dev database. Use that unless you need a
different database or environment; there is nothing to start.

- After changing anything under `resources/js` or `resources/sass`: `npm run build`.
- After changing routes, config or `.env`: `php artisan optimize:clear`. The
  container caches them when it starts, so a new route is a 404 until then.

```bash
cd /app/.claude/skills/run-where2fly
node driver.mjs <<'EOS'
nav http://127.0.0.1/
wait-for button.submitBtn:visible 5000
screenshot home
click button.submitBtn:visible
sleep 3000
screenshot search-results
console --errors
EOS
```

Screenshots land in `screenshots/` in the directory you run the driver from, so
run it from the skill directory, where they are git-ignored. The latest
`screenshot` is also copied to `screenshot.png`. Delete them when you're done.

| command | what it does |
|---|---|
| `nav <url>` | navigate |
| `wait-for text=<text>` or `wait-for <selector>` `[timeoutMs]` | wait until visible (no spaces in the text or selector) |
| `click <selector>` | click the first match (supports `:visible`, `text=`) |
| `fill <selector> <text...>` | fill an input (goes through React's input pipeline) |
| `press <key>` | keyboard press |
| `screenshot [name]` | full-page screenshot |
| `screenshot-element <selector> [name]` | crop to one element |
| `console --errors` | print captured console/page errors (without the flag: everything) |
| `eval <js>` | `page.evaluate` and print the result |
| `sleep <ms>` | pause |
| `quit` / `exit` | close browser |

### A scratch server on the test database

For pages behind `auth`, or anything that writes, keep the dev database
untouched by running a second server:

```bash
APP_CONFIG_CACHE=/tmp/no-config.php DB_DATABASE=where2fly_test \
  php artisan serve --no-reload --port=8011
```

- `APP_CONFIG_CACHE` must point at a file that doesn't exist. Otherwise the
  cached config wins, and the server uses the dev database.
- `--no-reload` is required: without it, `serve` drops these variables before
  starting the actual server.
- Set the variables on that command only. Exported in the shell that later runs
  the tests, they cause dozens of false failures.
- Run it as a background task and stop it by its own process id. `pkill -f
  "artisan serve"` also matches the shell running that command and kills it.

### The efbX app

The same pages, run the way efbX runs them (cross-origin, in a frame):

```bash
node efbx/dev/server.mjs http://127.0.0.1   # a fake efbX on http://localhost:5600
```

That is `npm run efbx:dev` without npm in between, so stopping the process
really stops it. It defaults to `http://localhost:8080`, which is right on the
host but not in the container. Run `npm run build` first. The app sits in an
iframe, so the driver's selectors don't reach into it; screenshots do show it.

## Test

```bash
php artisan test        # PHPUnit, ~330 tests, ~15s
npm test                # Vitest, ~300 tests
npm run lint            # ESLint
./vendor/bin/pint       # formats PHP; add --test to only check
```

PHPUnit uses the `where2fly_test` database. `phpunit.xml` and
`tests/CreatesApplication.php` keep it away from the dev database even when the
config is cached. `RefreshDatabase` wipes whatever it is connected to, so on an
older branch, check that both safeguards are there before running it.

If the suite suddenly takes ~15 minutes, the seeder is broken (every failing
test re-runs `migrate:fresh`): fix `TestAirportSeeder` first.

## Gotchas

- **Several submit buttons.** Find Arrival, Find Departure and Find Flights are
  links to separate pages, but a search form can hold a second, hidden submit
  button. `button.submitBtn:visible` always hits the right one.
- **A results URL beats driving the form.** The search is a plain GET, so go
  straight to
  `/search?icao=EGLL&direction=departure&codeletter=JM&airtimeMin=0&airtimeMax=8&metcondition=ANY&destinationWithRoutesOnly=0&destinationRunwayLights=0&destinationAirbases=0&flightDirection=0&temperatureMin=-60&temperatureMax=60&elevationMin=-2000&elevationMax=18000&rwyLengthMin=0&rwyLengthMax=17000`.
  Add `&airport=KORD` (or `?airport=KORD` on any map page) to open an airport
  card: the selection lives in the URL.
- **Logging in headlessly.** Login and register carry a Cloudflare Turnstile
  widget. With the dev `.env`'s testing key it passes in headless Chromium, so
  the real form works. Use a throwaway user on a scratch server.
- **The map needs a moment.** It is black until the tiles load: `sleep 3000`
  before a screenshot. Judge the map itself with `screenshot-element #map`,
  since full-page screenshots can dim it.
- **The driver's viewport is fixed at 1400×900.** The phone/tablet layout
  (below 1200px: drawer, bottom nav) needs its own script with
  `browser.newContext({ viewport: { width: 390, height: 844 }, isMobile: true,
  hasTouch: true })`, using the Playwright installed in this directory.
- **Stale PHP after a container rebuild.** `container/configs/php.ini` sets
  `opcache.validate_timestamps=0`, which makes Apache and the CLI, tests
  included, keep running old code. Check with `php -i | grep
  validate_timestamps`; if it is off, set it to 1 in
  `/usr/local/etc/php/php.ini`, delete the file cache in `/tmp/<32-hex id>*`
  and run `apachectl -k graceful`.
- **File ownership.** Commands here run as root, but Apache runs as `www-data`.
  If a page fails to write a log, view or cache file, run
  `chown -R www-data:www-data storage bootstrap/cache`.
