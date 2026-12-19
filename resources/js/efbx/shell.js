// efbX itself. The only module that touches window.top: it reads efbX's globals and calls its
// functions, and writes only its own dialog callback. Documented at sdk.efbx.io, except where noted.
import { createPrivateStore } from './privateStore';

// Undocumented: sent to apps as efbX puts them in the background and back
const RUNTIME_MESSAGE = 'efbx:runtime-state';
const RUNTIME_EVENT = 'efbxruntimestatechange';
const DIALOG_CALLBACK = 'w2fDialogConfirmed';

// Number(null) and Number('') are 0, which would pass for a coordinate
const finiteNumber = (value) => (value === null || value === '' || !Number.isFinite(Number(value)) ? undefined : Number(value));
const near = (a, b) => Math.abs(a - b) < 0.0005;

// The sim reports 0,0 or 0,90 while it sits in the main menu
const isUsablePosition = (lat, lon) => Math.abs(lat) <= 90 && Math.abs(lon) <= 180
    && !(near(lat, 0) && (near(lon, 0) || near(lon, 90)));

// Our own config.json (efbX fills it in) names the app's folder, half of the private store's key
export const loadAppFolder = async (mainUrl, fetchImpl = fetch) => {
    try {
        const config = await (await fetchImpl(new URL('json/config.json', mainUrl), { cache: 'no-store' })).json();

        return config.appfolder ?? config.appFolder ?? null;
    } catch {
        return null;
    }
};

// The other half. The same read as efbX's own getUserID()
export const loadUserId = async (top, fetchImpl = fetch) => {
    const usable = (id) => (id === undefined || id === null || String(id).trim() === '' ? null : String(id));

    try {
        const settings = await (await fetchImpl('/efbx/settings/get', { cache: 'no-store' })).json();
        const id = usable(settings?.root?.loggedInUserID);

        if (id) { return id; }
    } catch {
        // Fall through to the value efbX keeps on its own window
    }

    try {
        return usable(top?.userID);
    } catch {
        return null;
    }
};

const memoryStore = () => {
    const values = new Map();

    return {
        get: async (key) => values.get(key),
        set: async (key, value) => { values.set(key, value); },
        remove: async (key) => values.delete(key),
    };
};

// Without a user or folder, the sign-in and preferences last until the app closes
export const openStore = ({ appFolder, userId, fetchImpl }) => (appFolder && userId
    ? createPrivateStore({ appFolder, userId, ...(fetchImpl ? { fetchImpl } : {}) })
    : memoryStore());

export const createShell = (win = window) => {
    const read = (reader) => {
        try {
            return reader(win.top);
        } catch {
            return undefined;
        }
    };

    return {
        // When the sim isn't running, simData is { error }
        getPosition: () => {
            const data = read((top) => top.simData);

            if (!data || typeof data !== 'object' || data.error || read((top) => top.simStatus?.simConnected) === false) {
                return null;
            }

            const lat = finiteNumber(data.Latitude);
            const lon = finiteNumber(data.Longitude);

            if (lat === undefined || lon === undefined || !isUsablePosition(lat, lon)) {
                return null;
            }

            return { lat, lon, heading: finiteNumber(data.HeadingTrue) ?? null };
        },

        onActiveChange: (callback) => {
            let last = null;
            const emit = (active) => {
                if (active !== last) {
                    last = active;
                    callback(active);
                }
            };
            const onEvent = (event) => emit(event.detail?.active === true);
            const onMessage = (event) => {
                if (event.data?.type === RUNTIME_MESSAGE) {
                    emit(event.data.active === true);
                }
            };

            win.document.addEventListener(RUNTIME_EVENT, onEvent);
            win.addEventListener('message', onMessage);

            return () => {
                win.document.removeEventListener(RUNTIME_EVENT, onEvent);
                win.removeEventListener('message', onMessage);
            };
        },

        // Undocumented: efbX asks window.efbxLifecycle for our state before it suspends or closes the
        // app, and hands it back afterwards
        registerLifecycle: ({ capture, restore }) => {
            win.efbxLifecycle = {
                captureState: () => capture(),
                captureAutoCloseState: () => capture(),
                restoreState: (state) => {
                    if (state) { restore(state); }
                },
            };
        },

        canOpenApp: () => typeof read((top) => top.openApp) === 'function',
        openApp: (folder) => { read((top) => top.openApp(folder, false)); },

        // efbX puts `text` in its page as HTML: only ever pass our own words
        ask: ({ title, text, action }, onConfirm) => {
            const shown = read((top) => {
                // efbX calls a button's function by name, and looks for it on its own window
                top[DIALOG_CALLBACK] = () => {
                    delete top[DIALOG_CALLBACK];
                    top.hideNotifMain();
                    onConfirm();
                };
                top.showNotifMain(title, text, false, '/', action, DIALOG_CALLBACK, false);

                return true;
            });

            if (!shown && win.confirm(text)) { onConfirm(); }
        },

        // What a click on the link itself does, for links that ask first
        openLink: (url) => {
            const link = win.document.createElement('a');
            Object.assign(link, { href: url, target: '_blank', rel: 'noopener' });
            // In the page, so the click is counted like any other
            win.document.body.append(link);
            link.click();
            link.remove();
        },
    };
};
