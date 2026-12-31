// The efbX app: the website's own pages, running inside efbX. Loaded by efbx/main.html, which sets
// window.W2F_EFBX = { site, boot }: our address, and the answer of /efbx/boot (EfbxBootController).
import { http, router } from '@inertiajs/react';
import { route } from 'ziggy-js';

import { setHost } from './components/host/host';
import { pathToVisit } from './efbx/links';
import { loadPreferences } from './efbx/preferences';
import { createShell, loadAppFolders, loadUserId, openStore } from './efbx/shell';
import { createTransport } from './efbx/transport';

const TOKEN_KEY = 'token';

const { site, boot } = window.W2F_EFBX;

// Where this page really is. From the first visit on, the frame shows our pages' addresses instead,
// which efbX's server doesn't know: starting again has to come back here.
const mainUrl = window.location.href.split('#')[0];
const restartUrl = (path) => `${mainUrl}#${encodeURIComponent(path)}`;
const restart = (path) => {
    const url = restartUrl(path);

    // On main.html itself, a new hash alone would load nothing
    if (window.location.href.split('#')[0] === mainUrl) {
        window.location.hash = encodeURIComponent(path);
        window.location.reload();
    } else {
        window.location.replace(url);
    }
};

const addMeta = (name, content) => {
    const meta = document.createElement('meta');
    Object.assign(meta, { name, content: content ?? '' });
    document.head.append(meta);
};

const start = async () => {
    const shell = createShell();
    const [appFolders, userId] = await Promise.all([loadAppFolders(mainUrl), loadUserId(window.top)]);
    const store = await openStore({ appFolders, userId });
    const [preferences, token] = await Promise.all([loadPreferences(store), store.get(TOKEN_KEY).catch(() => null)]);

    const transport = createTransport({
        site,
        version: boot.appVersion,
        token: token ?? null,
        onTokenRejected: () => { store.remove(TOKEN_KEY).catch(() => {}); },
    });

    const here = () => window.location.pathname + window.location.search;

    setHost({
        name: 'efbx',
        hidesOrigin: true,
        assetUrl: (path) => site + path,
        request: transport.request,
        storage: () => preferences,
        // A worker can't start from another origin, but it can import from one
        workerUrl: (url) => URL.createObjectURL(new Blob([`import ${JSON.stringify(new URL(url, import.meta.url).href)};`], { type: 'text/javascript' })),
        reload: () => restart(here()),
        isOurs: (url) => transport.pathOf(url) !== null,
        open: (url) => restart(transport.pathOf(url) ?? '/'),
        signIn: async (next) => {
            transport.setToken(next);
            // Not saved: signed in until the app closes
            await store.set(TOKEN_KEY, next).catch((error) => console.warn('[w2f] sign-in not saved:', error));
        },
        getPosition: shell.getPosition,
        openApp: shell.openApp,
        onActiveChange: shell.onActiveChange,
    });

    // What the website's HTML holds (inertia.blade.php)
    document.documentElement.className = 'h-100';
    document.body.className = 'd-flex h-100 text-white bg-dark';
    addMeta('csrf-token', '');
    if (boot.sentry.dsn) {
        addMeta('sentry-dsn', boot.sentry.dsn);
        addMeta('sentry-release', boot.sentry.release);
        addMeta('sentry-environment', boot.sentry.environment);
    }
    window.Ziggy = { ...boot.ziggy, url: window.location.origin, port: Number(window.location.port) || null };
    window.route = route;

    const resumeAt = decodeURIComponent(window.location.hash.slice(1));
    const page = await transport.firstPage(resumeAt.startsWith('/') ? resumeAt : '/', boot.version);
    document.querySelector('meta[name="csrf-token"]').content = page.props.csrfToken;

    transport.connectInertia(http, restartUrl);

    // Only now: these read the host while loading
    await import('./boot');
    const [{ startApp }, { startAnalytics }] = await Promise.all([import('./app'), import('./efbx/analytics')]);

    const root = document.createElement('div');
    root.id = 'app';
    document.body.prepend(root);

    // From here on the frame shows our addresses. Before the first render, which already reads them
    window.history.replaceState(null, '', page.url);
    transport.start();
    await startApp(page);
    document.querySelector('.w2f-splash')?.remove();
    startAnalytics(boot.umami);

    document.addEventListener('click', (event) => {
        const path = pathToVisit(event, transport.pathOf);

        if (path !== null) {
            event.preventDefault();
            router.visit(path);
        }
    });

    shell.registerLifecycle({
        capture: () => {
            preferences.flush();

            return { path: here() };
        },
        restore: ({ path }) => {
            if (typeof path === 'string' && path.startsWith('/') && path !== here()) { router.visit(path, { replace: true }); }
        },
    });
    window.addEventListener('pagehide', () => preferences.flush());
};

// efbx/main.html shows its "can't reach Where2Fly" screen when this rejects
window.W2F_EFBX.started = start();
