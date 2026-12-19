// Ids in URLs (a list or scenery being edited) never reach analytics: umami calls this before every send,
// including the shell's client-side page views. It sends full URLs, and the referrer carries the id too.
// A classic script: the website inlines this file (layouts/tracking.blade.php), as it must run before umami's.
(() => {
    let lastView = null;
    const mask = (url) => url?.replace(/\/(lists|scenery)\/\d+\/edit/, '/$1/x/edit')
        .replace(/\/account\/recovery\/reset\/[^#]*/, '/account/recovery/reset/x')
        .replace(/\/connect\?[^#]*/, '/connect') // the efbX sign-in code
        .replace(/([?&])airport=[^&#]*&?/, '$1').replace(/[?&]$/, '');

    window.w2fBeforeSend = (type, payload) => {
        if (!payload) return payload;
        Object.assign(payload, { url: mask(payload.url), referrer: mask(payload.referrer) });

        // The selected airport lives in the URL (?airport=): opening a card is not a page view
        if (type === 'event' && !payload.name) {
            if (payload.url === lastView) return false;
            lastView = payload.url;
        }

        return payload;
    };

    // Back and Forward show a page already counted, as when a browser restores it from its cache
    window.w2fPageRestored = (url) => { lastView = mask(url); };
})();
