// localStorage's interface over efbX's private store, which answers asynchronously: everything is
// read once at start-up, and changes are written back together a moment later.
const KEY = 'preferences';
const WRITE_DELAY_MS = 1000;
// The store takes 64 KiB per write. Caches (the user's lists) can be fetched again; they stay in memory.
const MAX_VALUE_LENGTH = 8 * 1024;

export const loadPreferences = async (store) => {
    let values = {};
    let readable = true;

    try {
        values = { ...await store.get(KEY) };
    } catch {
        // Unreadable now is not empty: writing would replace what is saved
        readable = false;
    }

    let timer = null;

    const flush = () => {
        clearTimeout(timer);
        timer = null;

        const kept = Object.fromEntries(Object.entries(values).filter(([, value]) => value.length <= MAX_VALUE_LENGTH));

        return store.set(KEY, kept).catch(() => {});
    };
    const save = () => {
        if (readable) {
            timer ??= setTimeout(flush, WRITE_DELAY_MS);
        }
    };

    return {
        getItem: (key) => values[key] ?? null,
        setItem: (key, value) => { values[key] = String(value); save(); },
        removeItem: (key) => { if (key in values) { delete values[key]; save(); } },
        flush: () => { if (timer) { flush(); } },
    };
};
