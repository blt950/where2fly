# One codebase for where2fly.today and the EFBX app

## Context

`efbx-where2fly` is a separate React + MapLibre app that copies about 25 files from this repo and talks to a parallel JSON API (`/api/config`, `/api/airports`, and so on, on `feat/efbx`). That means maintaining two projects. Running the website in an iframe doesn't work:
- The session cookie is a third-party cookie inside EFBX's webview, and WKWebView on iPad blocks those.
- POSTs then fail CSRF.
- A cross-origin frame can't reach `window.top`, which the SimBrief plan and lifecycle hooks need.

The Inertia rewrite (`feat/responsive-redesign`) makes one codebase practical. Every page is a React component fed by JSON props from the same controllers. The client surface is small:
- Inertia: `Link` ×13, `router` ×9, `useForm` ×7, `usePage` ×8, `Head` ×19.
- Six `fetch` POSTs, all built with Ziggy's `route()`.
- Nine reads of `window.location`.

**The approach:** a second Vite entry, `resources/js/efbx.jsx`, mounts the **same** pages, AppShell and map inside EFBX. Only two things change:
- **Transport:** Vite aliases `@inertiajs/react` in the EFBX build to a small adapter. It fetches the same URLs from where2fly.today with `X-Inertia: true` and keeps its history in memory.
- **Identity:** the session id and an OAuth access token travel in headers, not cookies.

The server keeps one set of controllers, routes and props. The EFBX extras (the SimBrief prefill, own-aircraft marker, private store and lifecycle hooks) move in as a host layer.

## Decisions

- **Login in EFBX: OAuth device flow (RFC 8628).** EFBX's existing connections already sign in with a QR code or a typed code, so users know this pattern.
  - EFBX shows a code and a QR code, and the user approves it on where2fly.today/connect from any device.
  - This needs no redirect back into EFBX. PKCE can be layered on top if the server we pick supports it.
  - The app receives a token, keeps it in EFBX's private store (per user and per app), and the user can revoke it from /account.
- **Which backend the app calls:** the same web routes and controllers as the website (Inertia page JSON), plus the same `/api/airport|flights|scenery|mapdata` fetches. It does not use the public `/api/search`.
- **Not EFBX's remote-app mode:** EFBX's `remote-config.json` companion pages are cross-origin, with no `window.top`. We run as a local app instead, so the SDK's direct `window.top` access keeps working.
- **Account pages in EFBX:**
  - "Sign in" shows the device code and its QR code.
  - Register and Password reset depend on Turnstile, so in EFBX they show a QR code and link to where2fly.today; the user then signs in with the device code.
- **Feature parity:** nothing is hidden in EFBX. Admin, the account danger zone and the donate link all appear, gated exactly as on the web. EFBX tokens carry the same rights as a web login.
- **Telemetry:**
  - Sentry on, tagged `client=efbx`.
  - Umami on, under its **own umami site** (a separate website ID in the EFBX build). Pageviews are sent manually on each Inertia navigation, because the URL never changes inside EFBX.
  - Declare both services in the EFBX submission and on `privacy.blade.php`.
- **Branch:** the plan and the implementation go on `feat/responsive-redesign`.
- **Delivery (remote loader or bundled zip) is decided last.** The code is the same either way; only `efbx/main.html` and the build output change. See Phase 5.

## Phase 0: Spike in EFBX DevEnv (an hour, decides Phase 5)

1. Put a throwaway `main.html` in DevEnv to answer three questions:
   - Can it load `<script src="https://where2fly.today/…">`? Watch for CSP violations.
   - Does a `fetch` to where2fly.today with custom headers pass the CORS preflight?
   - What is EFBX's page origin? It's needed for the CORS config.
2. Ask the EFBX developers:
   - Is an app that loads its code remotely acceptable for submission?
   - Can a route (origin and destination) be passed to their SimBrief and eBrief apps through `openApp`?
   - Does EFBX reload app frames, which matters if Inertia writes its URLs into the frame's history?

## Phase 1: Web-side seams (no behavior change on the website)

- **`resources/js/components/host/`:**
  - `HostContext`, with a no-op web host as the default.
  - Port the EFBX host from the efbx repo: `src/host/{efbx,privateStore,installId,flightPlan,aircraft,bootstrap}.js` plus their tests.
  - Shared components ask the host for: a plan prefill (departure ICAO and codeletter on SearchForm), the own-aircraft position (`MapOwnAircraft` from the efbx repo), whether the app is active (pauses `MapWeather`, which the efbx copy already has), storage, and route hand-off.
- **Host-specific UI:** components check what the host can do (`host.canOpen('simbrief')`), not which client it is.
  - First case: `components/ui/SimbriefLink.jsx` opens EFBX's own SimBrief app through `host.openRoute('simbrief', {origin, destination})` when it can, and keeps the external dispatch.simbrief.com link on the web.
  - Passing the route into EFBX's SimBrief app isn't in the public SDK (only `openApp(folderName)` is), so confirm it with EFBX. Until then, EFBX opens the SimBrief app without the route.
  - The same check covers anything that should differ between the two; nothing is hidden for now.
- **Location helper:** route the nine `window.location` reads (useSelection, SearchResults, historyRestore and others) through one `currentUrl()`. It reads `usePage().url`, or `location` on the web.
- **Asset origin:** add an `assetUrl()` for `/fonts/` glyphs (`mapConfig.js` `GLYPHS_URL`), `/img/flags` and similar paths. It returns relative URLs on the web and absolute `https://where2fly.today/...` in EFBX.
- **`client` prop:** share `client: 'web' | 'efbx'` in `HandleInertiaRequests::share`. It is only for things the server builds, such as the nav (`NavigationHelper`) swapping the Login and Register links for the device-code screen. React components use the host capabilities instead.
- **Telemetry:** `components/utils/metrics.js` and the umami script take their website ID from the host. In EFBX the host sends a pageview on Inertia's `navigate` event, and Sentry is initialised with the `client` tag.

## Phase 2: Server: header-borne sessions for EFBX

- **New middleware `App\Http\Middleware\EfbxClient`,** in the web group after EncryptCookies and before StartSession. It only acts on requests with `X-W2F-Client: efbx/<ver>`:
  - Takes the session id from `X-W2F-Session` and sets it before StartSession reads it. It returns the id in the `X-W2F-Session` response header, so flash messages and validation errors (redirect back) work unchanged.
  - Turns `Authorization: Bearer` (the OAuth access token) into the logged-in user, so the `auth` and `verified` middleware work unchanged.
  - Skips the CSRF check for these requests. They carry no cookies, so nothing is sent automatically. Check the Laravel 13 CSRF middleware name and hook in the `laravel-13` skill.
- **CORS (`config/cors.php`):**
  - Cover the web paths as well as `api/*`.
  - Allow the headers `X-Inertia`, `X-Inertia-Version`, `X-W2F-*` and `Authorization`, and expose `X-W2F-Session` and `X-Inertia-Location`.
  - Keep `supports_credentials: false`. No cookies cross origins, so this opens no CSRF surface.
- **Sign-in:** the OAuth device grant, as described under Hardening. The /account page gets a "Connect EFBX" field to enter the device code, and a list of connected devices to revoke them. Migrations follow from the choice: Passport's own tables, or `add_efbx_device_codes_table` if built on Sanctum.
- **Hardening:**
  - Only the Bearer token proves who the user is; the header session carries only form state (flash messages and validation errors), so a leaked session id gives no access.
  - In EFBX mode the session cookie is never read, and the CSRF check is skipped only when the session came from the header.
  - Sign-in uses the standard OAuth device grant (RFC 8628). Use Laravel Passport's implementation if it fits Laravel 13; otherwise build the same shape on Sanctum. Give codes a short life, rate-limit them, and show the device on the confirm page.
  - EFBX tokens have the same rights as a web login. They expire after 90 days unused and are listed on /account so they can be revoked.
  - Logging out in EFBX revokes the token on the server, not just in the app.
  - Allow only EFBX's origins in CORS for the web paths, using the origins Phase 0 records.
- **Tests** (Feature):
  - A header session keeps flash and errors across a redirect.
  - A Bearer token authenticates `auth` routes.
  - An efbx POST without CSRF passes.
  - A cookie-session POST without CSRF still gets 419.
  - The device-code sign-in works, including expiry and revocation.

## Phase 3: EFBX entry and Inertia adapter

- **Check first: can we run the real Inertia client?** The installed `@inertiajs/core` 3.11 already has `http.setClient()`, which takes a custom HTTP client (`node_modules/@inertiajs/core/dist/index.js`, around line 2533).
  - A custom client could rewrite URLs to `https://where2fly.today` and add the EFBX headers, so the real `router`, `useForm`, `Link` and so on run unchanged.
  - The open problem is history: Inertia calls `history.pushState(page.url)` (around line 1865), which would put `/search?...` on EFBX's origin. Test whether that's harmless inside EFBX's frame, or whether it can be kept in memory.
  - If the real client works, the adapter below shrinks to the HTTP client plus a history fix.
- **Adapter, if the real client doesn't work: `resources/js/efbx/inertia/`.** It reimplements the five exports above with the same signatures.
  - `router.visit/get/post/replace/on` uses `fetch(absoluteUrl, {headers: X-Inertia, X-Inertia-Version, X-W2F-Session, Authorization})`.
  - Follows the 303 redirect (same-origin, so headers are kept), reads the page JSON and renders the component.
  - On a 409 version mismatch it does `location.reload()`.
  - `useForm` handles errors, processing, transform and reset. `Head` sets `document.title`. `Link` renders an `<a>` that intercepts clicks.
- **`resources/js/efbx.jsx`:**
  - Eager page glob, the same `AppShell` layout, and the EFBX host from Phase 1.
  - Ziggy config generated at build time (`php artisan ziggy:generate`, with url `https://where2fly.today`).
  - `http.js` adds the EFBX headers through a small hook instead of the CSRF meta tag.
  - First visit: `/` (or `/departures/` with the SimBrief plan prefilled).
- **Build:** `vite.efbx.config.js`, adapted from efbx-where2fly's `vite.config.mjs`.
  - A classic IIFE with the MapLibre worker as a separate IIFE through `setWorkerUrl`, and one CSS file.
  - Hashed names into `public/build/efbx/` plus a manifest.
  - `npm run build` builds both entries.
- **Drift guard:** run the existing page tests (`resources/js/__tests__/*Pages.test.jsx`) a second time against the adapter, so an Inertia upgrade or a new router call that the adapter lacks fails CI instead of failing in EFBX.
- **Tests:** Vitest for the adapter (visit, redirect, validation errors, version reload) and for the host adapters (moved from the efbx repo).

## Phase 4: The `/efbx` folder in this repo

- **`efbx/`** holds the EFBX app folder:
  - The template files, unchanged: `index.html`, `json/config.json`, `img/logo.png`.
  - `main.html`.
  - `scripts/package.mjs` (from the efbx repo) → `npm run efbx:package` writes the zip.
- **Dev page:** `efbx/dev.html` with the fake SimBrief plan (ENGM→EKCH), as in the efbx repo.
- **Repo cleanup:**
  - Archive `efbx-where2fly`.
  - Drop the now-unused `/api/config` and `/api/airports*` from `feat/efbx`, and keep the public `/api/search` and `/api/top`.
  - Move `SOURCES.md` and the AGPL notes into `efbx/README.md`.

## Phase 5: Delivery (after Phase 0)

- **Remote loader (preferred if EFBX allows it):**
  - `main.html` contains only a loader. It fetches `https://where2fly.today/build/efbx/manifest.json` with `cache: 'no-store'` and injects the hashed JS and CSS, which are cached forever. If they can't load, it shows a "Can't reach Where2Fly" screen with a retry button.
  - Every website deploy updates EFBX, and the Inertia version check reloads open apps. The zip only changes when the loader or the template does.
- **Bundled (fallback):**
  - `efbx:package` copies the build into the zip.
  - The server must then stay compatible with older props and pages. A 409 should then say "Update Where2Fly in EFBX" instead of reloading.

## Verification

- `php artisan test` (the new Feature tests) and `npx vitest run` (adapter and host tests). Run Pint.
- Web regression: the `run-where2fly` skill. Check that search, results, the airport card, login and lists behave exactly as before.
- EFBX in a browser: `efbx/dev.html` against local Docker, using a cross-origin port so CORS is really exercised.
  - Search, open the airport card (a fetch POST), sign in with the device code, and edit a list (useForm with a validation error, then a flash message).
- EFBX DevEnv on PC and iPad:
  - The map renders.
  - The SimBrief prefill works.
  - Device-code sign-in works.
  - An app switch pauses and resumes the radar.
  - No CSP errors.
