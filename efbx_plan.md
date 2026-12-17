# One codebase for where2fly.today and the EFBX app: implementation steps

## Status (2026-12-17)

Steps 0–3 are built and tested against a fake efbX in a browser (`npm run efbx:dev`), not yet in efbX itself. From step 4, the second build input, `/efbx/boot`, the loader and the fake shell are done. Packaging, and the bundled build if efbX refuses remote code, wait for the spike answers.

### Spike results (2026-12-17, PC and iPad in DevEnv)

- Remote scripts, ES modules and a blob worker importing from our site all load, and there is no CSP. The remote loader works technically; whether efbX allows it is their call.
- Requests with our headers reach where2fly.today. `history.pushState` breaks nothing; a suspended app resumes at its own address.
- A full close always reopens `main.html`; efbX calls only `resumeFromSuspend(null)`, never `captureState`.
- The iPad is an efbX remote screen of the PC: `http://10.0.1.3:35810`, **not a secure context**, with a Mac user agent containing `Mobile/`. The app uses no secure-context-only API.
- The private store answers `404 app_not_installed` in DevEnv, so sign-in and preferences last only until the app closes there. Asked efbX.
- `target="_blank"` replaces the whole app (known efbX issue). Asked efbX.
- `openApp('simbrief', false)` switches to efbX's SimBrief app, and our app resumes where it was on return.
- Decided: outside links stay as they are in efbX until efbX fixes them.

## Context

`efbx-where2fly` is a separate React app with its own screens and its own JSON API, so every feature has to be built twice. The goal is one codebase: the EFBX app runs the website's own Inertia pages, inside EFBX's page, against the same controllers.

An iframe can't do this. EFBX's webview drops third-party cookies, the site sends `X-Frame-Options: SAMEORIGIN`, and a cross-origin frame can't reach `window.top`.

This replaces the first version of `efbx_plan.md`. It is now checked against the code after the redesign was merged (`feat/efbx-app`, from `main` at 861b290).

## Decisions

| Topic | Decision |
| --- | --- |
| Branch | `feat/efbx-app`, one commit or more per step |
| Pages | Every page appears in EFBX, gated as on the web. Login, Register and Password reset are replaced (step 2) |
| Sign-in | Device code + QR (RFC 8628 shape), issuing **Sanctum** tokens. Same rights as a web login, dropped after 90 days unused, revocable on /account |
| SimBrief plan | **Nothing is prefilled.** The plan isn't read at all |
| SimBrief button | Opens EFBX's own SimBrief app. The route is passed only once EFBX confirms how |
| Telemetry | Sentry tagged `client=efbx`; umami under its own website ID |
| Old EFBX app | **Published.** `/api/config`, `/api/airports*` and the efbx key type stay. Removing them is a later task, outside this plan |
| Testing inside EFBX | `qa.where2fly.today` runs this branch |
| Delivery | Remote loader if EFBX accepts it, otherwise bundled (step 4) |

### What changed from the first version, and why

- **The real Inertia client stays.** `createInertiaApp` takes a `page`, and `http.onRequest/onResponse/onError` can redirect its requests. No replacement of `@inertiajs/react` is needed.
- **No `window.location` refactor.** Inside EFBX the pages see URLs on the frame's own origin (`page.url` is already a path). Only outgoing requests are rewritten to where2fly.today.
- **No CSRF exception.** With the session in a header, Laravel's `tokensMatch` passes using the shared `csrfToken` prop.
- **CORS stays open to all origins.** The config is global, and `api/*` must stay open for API users. It is safe because `supports_credentials` stays `false`: without cookies, another site can read only public pages.
- **A new marker header, `X-W2F-App`.** The published app already sends `X-W2F-Client: efbx/…` with an app key as its Bearer token, so that header can't identify the new app.

## Step 0: Spike page for EFBX DevEnv

I build it; you run it on the PC and an iPad and paste the result back. Steps 1–3 can proceed meanwhile, but step 4 waits for the answers.

1. Replace `efbx_plan.md` with this plan and commit.
2. Add `efbx/spike/main.html`, one self-contained page with a Copy button. It reports:
   - origin, `isSecureContext`, user agent, and CSP violations;
   - whether a remote classic script and a remote ES module load, and whether a blob worker can import a remote module (the map needs this);
   - whether a request with custom headers reaches `https://where2fly.today/api/user/authenticated` (it already allows CORS);
   - whether `history.pushState('/search?x=1')` is harmless: the private store still answers, and the app survives an app switch, a suspend and a reopen;
   - what `target="_blank"` links and `openApp('simbrief', false)` do.
3. Draft a message to the EFBX team:
   - May an app load its code from its own server?
   - How is a route passed to their SimBrief app?
   - How is an already published app updated?

**If `pushState` is harmful:** keep the frame's address fixed by wrapping `history.pushState/replaceState` in the EFBX entry. The pages that read `window.location` then need the helper from the first plan.

## Step 1: Server accepts the EFBX app on the normal routes

Everything keys off `X-W2F-App: efbx/<version>`. The website's behaviour doesn't change.

- **`App\Http\Middleware\EfbxClient`** (web and api groups, ahead of `statefulApi`):
  - Resolves the Bearer token through the `sanctum` guard and calls `Auth::setUser()`. `auth`, `verified` and `Auth::check()` in `API\MapController` then work unchanged.
  - Answers a dead token with `X-W2F-Token: invalid`, so the app forgets it.
  - Web routes: sets `Referer` from `X-W2F-Page` (a path only). Otherwise `back()` redirects to EFBX's origin after a validation error.
  - API routes: removes `Referer` and `Origin`. Sanctum treats `localhost` as stateful and would demand a CSRF token.
- **Session in a header:** a small `StartSession` subclass, swapped in for the web group.
  - For EFBX requests it takes the id from `X-W2F-Session`, never from the cookie, and returns it in the same header.
  - It carries only flash messages, old input and errors. The token alone says who the user is.
- **`config/cors.php`:** `paths` covers the web routes; expose `X-Inertia`, `X-Inertia-Location`, `X-Inertia-Redirect`, `X-Inertia-Version`, `X-W2F-Session` and `X-W2F-Token`; set a `max_age`.
- **Static files:** CORS headers for `/build`, `/fonts` and `/img` in `public/.htaccess`, and `a2enmod headers` in the `Dockerfile`.
- **Relative links:** server-sent hrefs use `route(…, absolute: false)` in `NavigationHelper`, `AlertHelper`, `UserController` (`recoveryUrl`) and `FeedbackController` (`loginUrl`).
- **Tokens:**
  - Add `HasApiTokens` to `User`.
  - Migration `add_expires_at_to_personal_access_tokens_table`: the 2019 table lacks the column, and `createToken()` writes it.
  - The 90-day rule goes in `Sanctum::authenticateAccessTokensUsing`.

## Step 2: Device sign-in

- **Migration** `create_efbx_device_codes_table`: hashed device code, short user code, user, approved, expires, last polled. A scheduled task prunes expired rows.
- **API** (rate-limited, no login):
  - `POST /api/efbx/device` returns the codes, the URL and the polling interval. Codes last 10 minutes.
  - `POST /api/efbx/device/token` answers `authorization_pending`, `slow_down`, `expired_token`, or the token. The token is given out once.
- **Website:**
  - `/connect?code=…` (`auth`, `verified`, rate-limited) shows what is asking and needs an explicit Approve, even when the code came from the QR.
  - `/account` lists connected devices, each with a Disconnect button.
- **Inside EFBX:**
  - `LoginController::showLogin` renders a new `EfbxConnect` page (code, QR, polling). After approval it goes to the page the user was heading for.
  - Register and Password reset render one page with a QR code and link to where2fly.today.
- **Logout in EFBX** deletes the current token and does **not** call `Auth::logout()`, which would cycle the remember token and sign out the user's browsers.
- **Cleanup:** resetting the password or deleting the account deletes all of the user's tokens.

## Step 3: EFBX entry and host layer

- **Shared start-up:** move the `createInertiaApp` part of `inertia.jsx` into a module that both entries use.
- **`components/host/host.js`:** one module-level host, with the website as the default, because `http.js` and `storage.js` aren't React code. It covers:
  - `assetUrl()` for flags, airline logos, the Ko-fi icon and `GLYPHS_URL`;
  - `request()` for `utils/http.js` (EFBX must send `credentials: 'omit'`, since `include` fails against open CORS);
  - `workerUrl()` for `MapProvider`, because a worker can't start from another origin: a blob that imports the real one;
  - `reload()` for `MapView` and the HTTP error fallback, returning to `main.html`, never to the current address;
  - `canOpen()/open()` for `SimbriefLink`, `getPosition()`, and `onActiveChange()` to pause `MapWeather`.
- **Ported from the efbx repo** with their tests: `efbx.js` (without the SimBrief plan parts), `privateStore.js`, `installId.js`, `bootstrap.js` and `MapOwnAircraft.jsx`.
- **`resources/js/efbx.jsx`:**
  1. Load the host, then the token and preferences from the private store. Preferences stay readable synchronously through `utils/storage.js`.
  2. Give Ziggy the frame's origin as its URL.
  3. Register the Inertia HTTP hooks: rewrite the URL, add the `X-W2F-*` and `Authorization` headers, and keep the returned session id.
  4. Fetch the first page as Inertia JSON and start the app.
  5. Turn clicks on plain internal links (such as Logout) into Inertia visits.
  6. Handle Inertia's `location` event (a new deploy) with `host.reload()`.
  7. Save and restore the current page through `efbxLifecycle`.
- **Telemetry:**
  - `sentry.js` takes its settings from the host instead of only from meta tags.
  - Umami follows `pushState` by itself, so no manual page views are needed.
  - The `w2fBeforeSend` filter moves to one file used by both. In EFBX it also replaces the hostname, so a user's local network address is never sent.

## Step 4: Build, loader and the `efbx/` folder

- **Build:** `resources/js/efbx.jsx` becomes a second input in `vite.config.mjs`. Both entries share chunks and the Inertia version. `renderBuiltUrl` makes asset URLs relative, so they load from another origin.
- **`GET /efbx/boot`** (no session, `no-store`): version, JS and CSS URLs, Ziggy routes, Sentry settings and the umami ID.
- **`efbx/`:**
  - EFBX's template files, with `json/config.json` copied unchanged so this stays an update of the same app.
  - `main.html` with the loader, and a "Can't reach Where2Fly" screen with Retry.
  - `npm run efbx:package` writes a QA or a production zip.
- **`efbx/dev/`:** a fake EFBX shell on another port (`fullAppData`, `simData`, the private store, `openApp`), so cross-origin behaviour is tested without EFBX.
- **If EFBX refuses remote code:** add a build with relative paths whose output goes into the zip. The server must then keep old bundles working, and a version mismatch must not force a reload.

## Step 5: QA, documentation and release

1. Deploy to QA and test in DevEnv on the PC and iPad.
2. Update `privacy.blade.php` (the EFBX app, umami, Sentry), the changelog, `CLAUDE.md` and `efbx/README.md` (including the licence notes from `SOURCES.md`).
3. Release the website first, then submit the zip to EFBX as an update.
4. Archive `efbx-where2fly` once the update is out. The old endpoints stay; `api_logs` shows when old versions stop calling them.

## What I need from you

- Step 0: run the spike page on the PC and iPad, and send the message to EFBX.
- Before step 5: create the umami site for EFBX (its ID goes in `UMAMI_WEBSITE_ID_EFBX`) and deploy the branch to QA.

## Verification

- **Before any PHPUnit run:** `bootstrap/cache/config.php` exists right now, and with it the tests would wipe the dev database. Point `APP_CONFIG_CACHE`, `APP_ROUTES_CACHE` and `APP_EVENTS_CACHE` at paths that don't exist, and confirm the database resolves to `where2fly_test`.
- **PHPUnit, new feature tests:**
  - A header session keeps errors and old input across a redirect, and `back()` returns to the right page.
  - A token authenticates both web and api routes; revoked and 90-day-idle tokens don't.
  - A session id without a token is a guest, and a session cookie is ignored in EFBX mode.
  - Device codes: pending, approved, expired, used twice, rate-limited.
  - Logout in EFBX leaves the remember token alone.
  - The old app's headers and endpoints behave exactly as before.
- **CSRF with curl**, since Laravel skips the check in unit tests: an EFBX POST with its token passes, and one without gets 419.
- **Vitest:** URL rewriting, headers, session and token handling, link clicks, reload on a new version, and the ported host tests. Also `npm run lint`, `npm run build` and Pint.
- **Website regression** (`run-where2fly`): search, results, airport card, login, lists, map and theme switch, on desktop and phone sizes.
- **Fake shell in a browser:** search, open a card, sign in by code, save a list with an error and then successfully, log out, go Back, switch theme, and stop the server to see the Retry screen.
- **EFBX DevEnv against QA:** the same list on the PC and iPad, plus an app switch, a reopen and the SimBrief button.
