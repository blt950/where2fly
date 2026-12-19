// Client for EFBX's private store: the same protocol as EFBX's /js/privateStore.js, so the page
// doesn't have to load EFBX's scripts. One key per request; 64 KiB per write, 1 MiB per user/app.

const RESERVED = ['__proto__', 'prototype', 'constructor'];

export const createPrivateStore = ({ appFolder, userId, fetchImpl = fetch }) => {
    if (!appFolder || !userId) {
        throw new Error('The private store needs the app folder and the signed-in user id.');
    }

    const request = async (action, key, value) => {
        if (typeof key !== 'string' || !key.length || key.length > 128 || RESERVED.includes(key)) {
            throw new Error('Private-store key must be 1-128 characters and not a reserved name.');
        }

        const response = await fetchImpl('/efbx/private-store', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-EfbX-Private-Store': '1' },
            credentials: 'same-origin',
            mode: 'same-origin',
            cache: 'no-store',
            referrerPolicy: 'same-origin',
            // A write outlives the app closing. Browsers cap these at 64 KiB, as the store does
            keepalive: action !== 'get',
            body: JSON.stringify({ appFolder, userId: String(userId), action, key, value }),
        });

        let body;
        try {
            body = await response.json();
        } catch {
            throw new Error('Private store unavailable.');
        }

        if (!response.ok || !body.ok) {
            throw new Error(body.error || 'Private-store request failed.');
        }

        return body;
    };

    return {
        get: async (key) => {
            const body = await request('get', key);

            return body.found ? body.value : undefined;
        },
        set: async (key, value) => {
            if (value === undefined) {
                throw new Error('Use remove() to delete a value.');
            }

            await request('set', key, value);
        },
        remove: async (key) => (await request('remove', key)).removed,
    };
};
