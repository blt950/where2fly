import '../tracking/beforeSend';

// efbX's address can be one on the user's own network: it doesn't belong in the statistics
export const hideOrigin = (filter, origin) => (type, payload) => {
    const result = filter(type, payload);

    if (!result) { return result; }

    const strip = (url) => (url?.startsWith(origin) ? url.slice(origin.length) : url);

    return {
        ...result,
        hostname: 'efbx',
        url: strip(result.url),
        // The first one is the frame we sit in
        referrer: result.referrer === document.referrer ? '' : strip(result.referrer),
    };
};

// umami follows pushState by itself, and the app's pages push their addresses as the website's do
export const startAnalytics = (websiteId) => {
    if (!websiteId) { return; }

    window.w2fBeforeSend = hideOrigin(window.w2fBeforeSend, window.location.origin);

    const script = document.createElement('script');
    Object.assign(script, { src: 'https://metrics.blt950.com/script.js', defer: true });
    Object.assign(script.dataset, { websiteId, beforeSend: 'w2fBeforeSend' });
    document.head.append(script);
};
