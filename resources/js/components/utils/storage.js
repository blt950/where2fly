import { getHost } from '../host/host';

const storage = () => getHost().storage();

// localStorage throws outright where a browser blocks site data, and every map call site sits on
// the render path — one unguarded read drops the whole map to the error fallback.
export const readStored = (key, fallback = null) => {
    try {
        const raw = storage().getItem(key);

        return raw === null ? fallback : JSON.parse(raw);
    } catch {
        return fallback;
    }
};

// For values written before this module, as bare text rather than JSON
export const readStoredText = (key) => {
    try {
        return storage().getItem(key);
    } catch {
        return null;
    }
};

export const writeStored = (key, value) => {
    try {
        storage().setItem(key, JSON.stringify(value));
    } catch {
        // Blocked or full: the map keeps working, it just forgets between visits.
    }
};

export const removeStored = (key) => {
    try {
        storage().removeItem(key);
    } catch {
        // Nothing to do — if we cannot clear it, we cannot have written it either.
    }
};
