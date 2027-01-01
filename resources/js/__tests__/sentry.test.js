// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const origin = window.location.origin;
let bodies;

// The real client up to its request, so what is checked is what would leave the browser
const start = async (host) => {
    vi.resetModules();
    vi.doMock('../components/host/host', async () => ({ getHost: () => ({ name: 'web', hidesOrigin: false, ...host }) }));
    vi.doMock('@sentry/react', async (original) => {
        const sentry = await original();

        return { ...sentry, init: (options) => sentry.init({ ...options, transport: () => ({ send: async ([, items]) => { bodies.push(...items); return { statusCode: 200 }; }, flush: async () => true }) }) };
    });
    await import('../sentry');

    return import('@sentry/react');
};

beforeEach(() => {
    bodies = [];
    document.head.innerHTML = '<meta name="sentry-dsn" content="https://key@sentry.test/1">';
    Object.defineProperty(document, 'referrer', { value: `${origin}/`, configurable: true });
});
afterEach(() => {
    vi.doUnmock('../components/host/host');
    vi.doUnmock('@sentry/react');
});

const payloads = (type) => bodies.filter(([header]) => header.type === type).map(([, payload]) => payload);

describe('crash reports', () => {
    const report = async (sentry) => {
        sentry.addBreadcrumb({ category: 'navigation', data: { from: `${origin}/top`, to: `${origin}/lists` } });
        sentry.captureException(new Error(`Failed at ${origin}/top`));
        sentry.sendFeedback({ message: 'It broke' }).catch(() => {});
        await sentry.flush(1000);
    };

    it('leave efbX\'s address out everywhere, feedback included', async () => {
        await report(await start({ name: 'efbx', hidesOrigin: true }));

        expect(payloads('event')).toHaveLength(1);
        expect(payloads('feedback')).toHaveLength(1);
        for (const payload of [...payloads('event'), ...payloads('feedback')]) {
            expect(JSON.stringify(payload)).not.toContain(origin);
            expect(payload.request.url).toContain('efbx://app');
        }
    });

    it('keep the website\'s address', async () => {
        await report(await start({}));

        expect(payloads('event')[0].request.url).toContain(origin);
    });

    it('skip Inertia visits that lost their connection, and only those', async () => {
        const { HttpNetworkError, HttpResponseError } = await import('@inertiajs/core');
        const sentry = await start({});
        sentry.captureException(new HttpNetworkError('Network error', `${origin}/top`));
        sentry.captureException(new HttpResponseError('Request failed with status 500', {}, `${origin}/top`));
        await sentry.flush(1000);

        expect(payloads('event').map((event) => event.exception.values[0].type)).toEqual(['HttpResponseError']);
    });
});
