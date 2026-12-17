# Where2Fly in efbX

The efbX app runs the website's own pages. This folder holds only what is specific to efbX:

| Path | What it is |
| --- | --- |
| `main.html` | What efbX opens. It loads the app from the site named in its `w2f-site` tag, or shows a "Try again" screen |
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

Copy `main.html` into the app's folder (`efbFiles/<folder>`) and set `w2f-site` to the site to test. It must be one efbX can reach, with HTTPS if efbX itself uses it.

## Settings on the server

`UMAMI_WEBSITE_ID_EFBX` is the app's own site in umami. Without it, the app sends no statistics.

Packaging for efbX isn't done yet: it waits for the answers in `spike/README.md`.
