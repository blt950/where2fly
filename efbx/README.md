# Where2Fly in efbX

The efbX app runs the website's own pages. This folder holds only what is specific to efbX:

| Path | What it is |
| --- | --- |
| `main.html` | What efbX opens. It loads the app from the site named in its `w2f-site` tag, or says what is wrong |
| `index.html`, `json/`, `img/` | efbX's own app template, unchanged but for the logo |
| `package.mjs` | Makes the folder and zip for efbX |
| `dev/` | A fake efbX for a normal browser |
| `spike/` | A test page for questions about efbX itself. Remove it once they are answered |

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

Copy the files from the new folder in `efbx/dist` into the app's folder (`efbFiles/<folder>`), then close DevEnv in the app switcher and open it again. The site must be one efbX can reach.

In DevEnv the private store answers "app not installed", so the login and preferences last until the app closes.

## Submit it to efbX

```sh
npm run efbx:package
```

This writes `efbx/dist/where2fly-efbx-<version>.zip`, which always loads https://where2fly.today. Release the website first. After that, a new zip is needed only when something in this folder changes: the app itself is always the version the site runs.

## Settings on the server

`UMAMI_WEBSITE_ID_EFBX` is the app's own site in umami. Without it, the app sends no statistics.
