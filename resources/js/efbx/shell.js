// efbX itself. The only module that reads window.top: it takes efbX's globals and
// never writes to them. Documented at sdk.efbx.io, except where noted.
import { createPrivateStore } from './privateStore';

// Undocumented: sent to apps as efbX puts them in the background and back
const RUNTIME_MESSAGE = 'efbx:runtime-state';
const RUNTIME_EVENT = 'efbxruntimestatechange';

// Number(null) and Number('') are 0, which would pass for a coordinate
const finiteNumber = (value) => (value === null || value === '' || !Number.isFinite(Number(value)) ? undefined : Number(value));
const near = (a, b) => Math.abs(a - b) < 0.0005;

// The sim reports 0,0 or 0,90 while it sits in the main menu
const isUsablePosition = (lat, lon) => Math.abs(lat) <= 90 && Math.abs(lon) <= 180
    && !(near(lat, 0) && (near(lon, 0) || near(lon, 90)));

// The app's folder, half of the private store's key: the name in our config.json (efbX fills it in),
// then the one we run from. In DevEnv only the second is right: it has an `efbx_dev_` prefix.
export const loadAppFolders = async (mainUrl, fetchImpl = fetch) => {
    const folders = [decodeURIComponent(new URL(mainUrl).pathname.split('/').at(-2) ?? '')];

    try {
        const config = await (await fetchImpl(new URL('json/config.json', mainUrl), { cache: 'no-store' })).json();

        folders.unshift(config.appfolder ?? config.appFolder);
    } catch {
        // The address alone will do
    }

    return [...new Set(folders.filter(Boolean))];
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

// efbX's answer for a folder it doesn't know
const UNKNOWN_FOLDER = 'app_not_installed';

// The store of the first folder efbX knows. Without one, or without a user, the sign-in and
// preferences last until the app closes.
export const openStore = async ({ appFolders, userId, fetchImpl }) => {
    for (const appFolder of userId ? appFolders : []) {
        const store = createPrivateStore({ appFolder, userId, ...(fetchImpl ? { fetchImpl } : {}) });
        const error = await store.get('token').then(() => null, (reason) => reason);

        // Any other error may pass, and the folder is right
        if (error?.message !== UNKNOWN_FOLDER) { return store; }
    }

    console.warn('[w2f] efbX has no private store for this app, so nothing is kept after it closes:', { appFolders, userFound: Boolean(userId) });

    return memoryStore();
};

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

        // Another efbX app, by its folder. Only the first two arguments are documented; `params` is a query string
        openApp: (folder, params) => win.top.openApp(folder, false, false, false, null, params),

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
    };
};
