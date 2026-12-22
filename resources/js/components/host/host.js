// What the pages run in: a browser tab on our own site, or the efbX app (efbx.jsx), where they
// run on efbX's origin. A module, not React context: http.js and storage.js need it too. The efbX
// entry sets its host before it imports anything else.
const browser = {
    name: 'web',
    hidesOrigin: false,

    // Where a file under public/ is loaded from
    assetUrl: (path) => path,
    request: (url, init) => fetch(url, { credentials: 'include', ...init }),
    // Reading it throws outright where a browser blocks site data
    storage: () => localStorage,
    workerUrl: (url) => url,
    reload: () => window.location.reload(),
    // A full page load
    open: (url) => window.location.assign(url),

    // Whether a link stays on Where2Fly
    isOurs: (url) => new URL(url).hostname === window.location.hostname,

    // efbX only
    signIn: null,
    getPosition: null,
    onActiveChange: () => () => {},
};

let current = browser;

export const getHost = () => current;
export const setHost = (host) => { current = { ...browser, ...host }; };
export const assetUrl = (path) => current.assetUrl(path);
