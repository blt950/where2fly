// Ids in URLs (a list or scenery being edited) never reach analytics: umami calls this before every send,
// including the shell's client-side page views. It sends full URLs, and the referrer carries the id too.
// A classic script: the website inlines this file (layouts/tracking.blade.php), as it must run before umami's.
(() => {
    let lastView = null;
    const mask = (url) => url?.replace(/\/(lists|scenery)\/\d+\/edit/, '/$1/x/edit')
        .replace(/\/account\/recovery\/reset\/[^#]*/, '/account/recovery/reset/x')
        // The user's id, a hash of their email and a signature: an expired link's error page keeps its URL
        .replace(/\/account\/verify\/[^/?#]+\/[^#]*/, '/account/verify/x')
        .replace(/\/connect\?[^#]*/, '/connect') // the efbX sign-in code
        .replace(/([?&])airport=[^&#]*&?/, '$1').replace(/[?&]$/, '');

    const VITALS = ['ttfb', 'fcp', 'lcp', 'cls', 'inp'];
    const has = (payload, vital) => payload[vital] !== undefined;

    window.w2fBeforeSend = (type, payload) => {
        if (!payload) return payload;
        Object.assign(payload, { url: mask(payload.url), referrer: mask(payload.referrer) });

        // The selected airport lives in the URL (?airport=): opening a card is not a page view
        if (type === 'event' && !payload.name) {
            if (payload.url === lastView) return false;
            lastView = payload.url;
        }

        // umami measures anew on every pushState and replaceState, which Inertia also calls for its own
        // state: most rows measured nothing, and one from before the first paint has no layout shift yet.
        if (type === 'performance') {
            if (has(payload, 'ttfb') && !has(payload, 'fcp')) delete payload.cls;
            if (!VITALS.some((vital) => has(payload, vital))) return false;
        }

        return payload;
    };

    // Back and Forward show a page already counted, as when a browser restores it from its cache
    window.w2fPageRestored = (url) => { lastView = mask(url); };
})();
