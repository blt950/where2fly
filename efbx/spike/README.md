# EFBX spike

A throwaway page that answers what `efbx_plan.md` needs to know before the app is packaged (step 4).

1. In the Where2Fly folder in EFBX DevEnv (`efbFiles/<folder>`), keep a copy of `main.html`.
2. Replace it with the `main.html` in this folder, then close and reopen DevEnv.
3. Follow the steps on the page, on the PC and on an iPad.
4. Paste both reports back, and put the old `main.html` back.

The report holds the address and browser version of your EFBX. It says whether a user id was found, never the id itself.

## Message to the EFBX team

> Hi! We're rebuilding the Where2Fly app so that it shares its code with our website, where2fly.today. Four questions before we submit it:
>
> 1. May an app load its JavaScript and CSS from its own server (https://where2fly.today) when it starts, with only a small loader in the submitted ZIP? Fixes would then reach users without a new submission. If not, we'll put everything in the ZIP.
> 2. We'd like a "SimBrief" button that opens your SimBrief app with a departure and destination filled in. Is there a supported way to pass these, for example through `openApp`?
> 3. How do we submit an update to an app that is already published, and does the private store keep its data through the update?
> 4. In DevEnv, `POST /efbx/private-store` answers `404 app_not_installed` (the DevEnv `config.json` has appID `TEMPLATE`). Is there a way to test the private store before an app is published, and does it work for an app once it is installed?
> 5. A link with `target="_blank"` replaces the whole app with the linked page. Until that's fixed, is there a supported way to open an outside link (Windy, Navigraph) without leaving the app?
>
> For your review, the app contacts: where2fly.today, CARTO (map), RainViewer (weather radar), Tilezen (terrain), Sentry (crash reports) and our own umami server, metrics.blt950.com (anonymous usage statistics).
