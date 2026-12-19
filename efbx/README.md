# Where2Fly in efbX

The efbX app runs the website's own pages. This folder holds only what is specific to efbX:

| Path | What it is |
| --- | --- |
| `main.html` | What efbX opens. It loads the app from the site named in its `w2f-site` tag, or says what is wrong |
| `index.html`, `json/`, `img/` | efbX's own app template, unchanged but for the logo |
| `package.mjs` | Makes the zip for efbX, in `dist/` |
| `dev/` | A fake efbX for a normal browser |

The app's code is in `resources/js/efbx.jsx` and `resources/js/efbx/`. How it fits together is in the root `CLAUDE.md`.

## Try it in a browser

```sh
npm run build
npm run efbx:dev                                  # the site on http://localhost:8080
npm run efbx:dev -- https://qa.where2fly.today    # or another one
```

Open <http://localhost:5600>. The buttons at the top put the app in the background, suspend it, reopen it, and switch the simulator on and off. Sign-in and preferences last until the fake efbX stops.

The site needs the migrations (`php artisan migrate`) and, with cached routes or config, `php artisan optimize`.

## Try it in efbX DevEnv

Once: copy `json/config.example.json` to `json/config.json` and set `appfolder` to your DevEnv folder (efbX: Settings → Developers). That file is ignored by git, as the name is made along with your API key.

```sh
npm run efbx:package -- https://qa.where2fly.today
```

Unpack the new zip in `efbx/dist` into the app's folder (`efbFiles/<folder>`), then close DevEnv in the app switcher and open it again. The site must be one efbX can reach.

In DevEnv the private store answers "app not installed", so the login and preferences last until the app closes.

## Submit it to efbX

```sh
npm run efbx:package
```

This writes `efbx/dist/where2fly-efbx-<version>.zip`, which always loads https://where2fly.today. Release the website first. The app itself is always the version the site runs, so a new zip is needed only for:

- `main.html`: the loading screen, its error messages, or the site's address;
- `index.html`, `json/config.json` or `img/logo.png`, for example when efbX changes its app template.

efbX updates everyone's app when they restart it, so nearly all users have a new zip within a few weeks. Until then the site must go on supporting the old `main.html`: `/efbx/boot` with its `script`, the `window.W2F_EFBX` it sets (`site`, `boot`, `started`), and the `.w2f-splash` the app removes.

## Settings on the server

`UMAMI_WEBSITE_ID_EFBX` is the app's own site in umami. Without it, the app sends no statistics.

## What efbX does

Found in DevEnv on a PC and an iPad, December 2026:

- The iPad is a remote screen of the PC's efbX, on plain HTTP: browser features that need HTTPS are missing there. It says it's a Mac, but with `Mobile/` in its user agent.
- Code from another site may be loaded; efbX has agreed to it.
- A suspended app resumes where it was. A closed one always starts again from `main.html`.
- A link with `target="_blank"` replaces the whole app. efbX knows about it. Until it's fixed, the airport card leaves out Windy, Navigraph and SimBrief.
- `window.top.openApp('simbrief', false)` opens efbX's SimBrief app, but there is no known way to pass it a route.

## After the new app is out

The app published before this one uses `/api/config`, `/api/airports*` and API keys of the efbx type. Remove them once `api_logs` shows no more calls from it.
