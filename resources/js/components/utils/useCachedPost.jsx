import { useEffect, useState } from 'react';

import { postJson, reportError } from './http';

// One request per URL and body, shared by everyone who asks (a tab's count and the card behind it).
// Answers expire, since the airport card carries the weather; a failed request is forgotten.
const MAX_AGE_MS = 5 * 60 * 1000;
const cache = new Map();
// Every mounted hook, told when a request starts: a retry in one card also reaches the others
const listeners = new Set();

const keyOf = (url, body) => `${url} ${JSON.stringify(body)}`;

const fresh = (key) => {
    const entry = cache.get(key);

    if (entry && Date.now() - entry.at > MAX_AGE_MS) {
        cache.delete(key);
        return undefined;
    }

    return entry;
};

export const cachedPost = (url, body, { emptyOn404 = false } = {}) => {
    const key = keyOf(url, body);

    if (!fresh(key)) {
        const entry = { at: Date.now(), value: undefined };

        entry.request = postJson(url, body)
            .then((response) => {
                if (response.status === 404 && emptyOn404) return {};
                if (!response.ok) throw new Error(`Request to ${url} failed (${response.status})`);

                return response.json().then((json) => json.data ?? {});
            })
            .then((value) => {
                entry.value = value;
                return value;
            })
            .catch((error) => {
                cache.delete(key);
                reportError(error);
                throw error;
            });

        cache.set(key, entry);
        listeners.forEach((listener) => listener(key));
    }

    return cache.get(key).request;
};

// What an earlier request already answered, for a first render without a loading flash
const settled = (url, body) => (body ? fresh(keyOf(url, body))?.value ?? null : null);

export const clearRequestCache = () => cache.clear();

// `body` null (or `enabled` false) means nothing to ask yet. `data` is null until there's an answer.
export const useCachedPost = (url, body, { enabled = true, emptyOn404 = false } = {}) => {
    const key = body && enabled ? keyOf(url, body) : null;
    // Kept with the request it answers, so a render for another request never shows it
    const [answer, setAnswer] = useState(null);

    useEffect(() => {
        if (!key) {
            return undefined;
        }

        let live = true;
        const follow = () => cachedPost(url, body, { emptyOn404 }).then(
            (data) => { if (live) setAnswer({ key, data }); },
            () => { if (live) setAnswer({ key, failed: true }); },
        );
        const onStart = (started) => { if (started === key) follow(); };

        follow();
        listeners.add(onStart);

        return () => {
            live = false;
            listeners.delete(onStart);
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [key]);

    const current = key && answer?.key === key ? answer : null;

    return {
        data: current?.data ?? (key ? settled(url, body) : null),
        failed: current?.failed === true,
        retry: () => {
            setAnswer(null);
            // The hook itself follows the new request, through its listener
            cachedPost(url, body, { emptyOn404 }).catch(() => {});
        },
    };
};
