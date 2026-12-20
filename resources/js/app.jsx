import { createElement } from 'react';
import { createRoot } from 'react-dom/client';
import { createInertiaApp, router } from '@inertiajs/react';
import { captureException, ErrorBoundary } from '@sentry/react';

import AppShell from './components/shell/AppShell';
import { watchHistoryRestores } from './components/shell/historyRestore';
import { restoreSelectionInPlace } from './components/shell/useSelection';
import { getHost } from './components/host/host';
import { MapFallback } from './components/map/MapView';

const FORM_FAILED = { key: 'form-failed', variant: 'danger', text: 'Something went wrong on our side. Please try again in a moment.' };

const pages = import.meta.glob('./pages/**/*.jsx');

// Starts the pages, for the website (inertia.jsx) and the efbX app (efbx.jsx). `page` is the first one;
// the website's is in its HTML, where Inertia finds it.
export const startApp = (page) => {
    restoreSelectionInPlace();

    let lastVisit = null;
    let isProduction = true;
    router.on('navigate', (event) => { isProduction = event.detail.page.props.isProduction; });
    router.on('start', (event) => {
        if (!event.detail.visit.prefetch) {
            lastVisit = event.detail.visit;
        }
    });

    router.on('httpException', (event) => {
        const { response } = event.detail;

        // The server's own error pages (pages/Error.jsx) render as pages; only crashes are worth a report
        if (response.headers['x-inertia']) {
            if (response.status >= 500) {
                captureException(new Error(`Inertia visit failed (${response.status})`));
            }

            return;
        }

        // Maintenance (503) is planned: one report per visitor per navigation during a deploy would bury
        // the real ones.
        if (response.status !== 503) {
            captureException(new Error(`Inertia visit got a non-Inertia response (${response.status})`));
        }

        // Anything else (a proxy's 502, maintenance mode) gets a full page load, so the browser shows it
        // as a page instead of Inertia's raw-HTML modal
        if (!lastVisit || lastVisit.method === 'get') {
            event.preventDefault();
            getHost().open(lastVisit ? String(lastVisit.url) : window.location.href);

            return;
        }

        // A form can't be loaded again like that: it stays as it is, with an alert. In development the
        // modal is left to open, as it shows Laravel's debug page.
        if (isProduction) {
            event.preventDefault();
            router.replace({
                props: (props) => ({ ...props, alerts: { ...props.alerts, messages: [FORM_FAILED] } }),
                preserveState: true,
            });
        }
    });
    router.on('networkError', (event) => captureException(event.detail.exception ?? new Error('Inertia network error')));

    // fetch() callers read the meta tag; keep it current after a session restart. Only server responses
    // (`success`), never a restored history entry, which carries the token of its time.
    router.on('success', (event) => {
        const token = event.detail.page.props.csrfToken;

        if (token) {
            document.querySelector('meta[name="csrf-token"]')?.setAttribute('content', token);
        }
    });

    watchHistoryRestores(router);

    return createInertiaApp({
        page,
        // Same format as the server-rendered <title> (layouts/header.blade.php).
        title: (title) => (title ? `Where2Fly | ${title}` : 'Where2Fly'),
        resolve: async (name) => {
            const load = pages[`./pages/${name}.jsx`];

            // A component name with no file is a typo in a controller's Inertia::render()
            if (!load) {
                throw new Error(`Inertia page "${name}" not found: no resources/js/pages/${name}.jsx`);
            }

            const page = (await load()).default;

            // One persistent layout for every page: it owns the map, so the map outlives visits.
            page.layout ??= (child) => createElement(AppShell, null, child);

            return page;
        },
        setup({ el, App, props }) {
            // The phone CSS addresses the layout as body's direct flex child; the root is that child.
            el.className = 'd-flex w-100 h-100 mx-auto flex-column';

            createRoot(el).render(
                <ErrorBoundary fallback={<MapFallback />}>
                    <App {...props} />
                </ErrorBoundary>,
            );
        },
        progress: { color: '#ddb81c' },
    });
};
