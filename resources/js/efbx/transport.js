// Every request from the efbX app to Where2Fly. The pages think they run on our site: they see URLs
// on the frame's own origin, and only here do those become requests to the site. Cookies don't work
// across origins, so the login (a token) and the session travel in headers.
const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';

// Laravel's format, 40 letters and digits. Ours from the start, not the server's: the browser follows
// redirects with the headers it first sent, so an id that came with one would miss what it flashed.
const newSessionId = () => Array.from(crypto.getRandomValues(new Uint8Array(20)), (byte) => byte.toString(16).padStart(2, '0')).join('');

export const createTransport = ({ site, version, token = null, onTokenRejected = () => {} }) => {
    let currentToken = token;
    let session = newSessionId();
    // Until the first page is on screen, the frame's address is main.html, not one of ours
    let started = false;

    const here = () => window.location;

    // Our own pages and API, whichever of the two origins the URL names; null for any other site
    const pathOf = (url) => {
        const parsed = new URL(url, here().href);

        return [here().origin, site].includes(parsed.origin) ? parsed.pathname + parsed.search + parsed.hash : null;
    };

    const headers = () => ({
        'X-W2F-App': `efbx/${version}`,
        'X-W2F-Page': started ? here().pathname + here().search : '/',
        'X-CSRF-TOKEN': csrfToken(),
        'X-W2F-Session': session,
        ...(currentToken ? { Authorization: `Bearer ${currentToken}` } : {}),
    });

    // `get` reads a response header. `sent` is the token the request went out with: an answer to an
    // older one must not sign out the login that replaced it.
    const received = (get, sent) => {
        session = get('x-w2f-session') ?? session;

        if (get('x-w2f-token') === 'invalid' && currentToken && sent === currentToken) {
            currentToken = null;
            onTokenRejected();
        }
    };

    const tokenIn = (sentHeaders) => sentHeaders?.Authorization?.slice('Bearer '.length) ?? null;

    const request = async (url, init = {}) => {
        const path = pathOf(url);

        if (path === null) { return fetch(url, init); }

        const signed = { ...init.headers, ...headers() };
        const response = await fetch(site + path, { ...init, credentials: 'omit', headers: signed });
        received((name) => response.headers.get(name), tokenIn(signed));

        return response;
    };

    return {
        pathOf,
        request,
        setToken: (next) => { currentToken = next; },
        start: () => { started = true; },

        // The first page, which on the website comes inside the HTML
        firstPage: async (path, assetVersion) => {
            // `//other.site` starts with a slash too
            const response = await request(pathOf(path) ?? '/', {
                headers: { 'Accept': 'text/html, application/xhtml+xml', 'X-Requested-With': 'XMLHttpRequest', 'X-Inertia': 'true', 'X-Inertia-Version': assetVersion },
            });

            // Error pages are pages too. A 409 here would mean the site was updated this very second
            if (!response.headers.get('x-inertia') || response.status === 409) {
                throw new Error(`No page (HTTP ${response.status})`);
            }

            return response.json();
        },

        // Inertia's own requests. `restartUrl` gives the address that starts the app anew on a path.
        connectInertia: (http, restartUrl) => {
            const client = http.getClient();

            http.setClient({
                request: async (config) => {
                    const path = pathOf(config.url);

                    if (path === null) { return client.request(config); }

                    const signed = { ...config.headers, ...headers() };
                    const read = (response) => received((name) => response?.headers?.[name] ?? null, tokenIn(signed));

                    try {
                        const response = await client.request({ ...config, url: site + path, headers: signed });
                        read(response);

                        return response;
                    } catch (error) {
                        const { response } = error;
                        read(response);

                        // The site was updated: where a browser would load the page again, start again
                        const location = response?.headers?.['x-inertia-location'];
                        if (location && pathOf(location) !== null) {
                            response.headers['x-inertia-location'] = restartUrl(pathOf(location));
                        }

                        throw error;
                    }
                },
            });
        },
    };
};
