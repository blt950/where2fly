import { useCallback, useEffect, useRef, useState } from 'react';

import { postJson } from './http';

// OAuth's device flow (RFC 8628), the app's side: get a code to show, then poll until the user has
// approved it on the website. `onToken` gets the token, once.
export const useDeviceCode = (onToken) => {
    const [state, setState] = useState({ status: 'loading', codes: null });
    const [attempt, setAttempt] = useState(0);
    const callback = useRef(onToken);

    useEffect(() => { callback.current = onToken; });

    useEffect(() => {
        let stopped = false;
        let timer = null;

        const poll = async (codes, interval) => {
            let body = {};
            try {
                const response = await postJson(route('api.efbx.device.token'), { device_code: codes.device_code });
                body = await response.json();
            } catch {
                // Offline for a moment: the next poll tries again
            }

            // Even if the page was left meanwhile: the server hands the token out only once
            if (body.access_token) {
                callback.current(body.access_token);
                return;
            }

            if (stopped) { return; }

            if (body.error === 'expired_token') {
                setState({ status: 'expired', codes: null });
                return;
            }

            const next = body.error === 'slow_down' ? interval + 5 : interval;
            timer = setTimeout(() => poll(codes, next), next * 1000);
        };

        postJson(route('api.efbx.device'), {})
            .then((response) => {
                if (!response.ok) { throw new Error(`No code (${response.status})`); }

                return response.json();
            })
            .then((codes) => {
                if (stopped) { return; }

                setState({ status: 'waiting', codes });
                timer = setTimeout(() => poll(codes, codes.interval), codes.interval * 1000);
            })
            .catch(() => { if (!stopped) { setState({ status: 'error', codes: null }); } });

        return () => {
            stopped = true;
            clearTimeout(timer);
        };
    }, [attempt]);

    const renew = useCallback(() => {
        setState({ status: 'loading', codes: null });
        setAttempt((count) => count + 1);
    }, []);

    return { ...state, renew };
};
