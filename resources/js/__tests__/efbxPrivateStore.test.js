import { describe, expect, it, vi } from 'vitest';

import { createPrivateStore } from '../efbx/privateStore';

const answer = (body, { ok = true, status = 200 } = {}) => vi.fn(async () => ({ ok, status, json: async () => body }));

describe('createPrivateStore', () => {
    it('needs the app folder and the user id', () => {
        expect(() => createPrivateStore({ appFolder: 'w2f' })).toThrow();
        expect(() => createPrivateStore({ userId: '42' })).toThrow();
    });

    it('posts one key per request to EFBX', async () => {
        const fetchImpl = answer({ ok: true, found: true, value: { a: 1 } });
        const store = createPrivateStore({ appFolder: 'w2f', userId: 42, fetchImpl });

        await expect(store.get('prefs')).resolves.toEqual({ a: 1 });

        const [url, init] = fetchImpl.mock.calls[0];
        expect(url).toBe('/efbx/private-store');
        expect(init).toMatchObject({ method: 'POST', headers: { 'X-EfbX-Private-Store': '1' } });
        expect(JSON.parse(init.body)).toEqual({ appFolder: 'w2f', userId: '42', action: 'get', key: 'prefs' });
    });

    it('returns undefined for a key that was never saved', async () => {
        const store = createPrivateStore({ appFolder: 'w2f', userId: '42', fetchImpl: answer({ ok: true, found: false }) });

        await expect(store.get('prefs')).resolves.toBeUndefined();
    });

    it('sends the value on set, and refuses undefined', async () => {
        const fetchImpl = answer({ ok: true });
        const store = createPrivateStore({ appFolder: 'w2f', userId: '42', fetchImpl });

        await store.set('prefs', { b: 2 });
        expect(JSON.parse(fetchImpl.mock.calls[0][1].body)).toMatchObject({ action: 'set', key: 'prefs', value: { b: 2 } });

        await expect(store.set('prefs', undefined)).rejects.toThrow(/remove/);
    });

    it('lets writes, not reads, outlive the page', async () => {
        const fetchImpl = answer({ ok: true });
        const store = createPrivateStore({ appFolder: 'w2f', userId: '42', fetchImpl });
        await store.set('prefs', {});
        await store.remove('prefs');
        await store.get('prefs');

        expect(fetchImpl.mock.calls.map(([, init]) => init.keepalive)).toEqual([true, true, false]);
    });

    it.each(['', '__proto__', 'x'.repeat(129), 7])('refuses the key %j', async (key) => {
        const fetchImpl = answer({ ok: true });
        const store = createPrivateStore({ appFolder: 'w2f', userId: '42', fetchImpl });

        await expect(store.get(key)).rejects.toThrow();
        expect(fetchImpl).not.toHaveBeenCalled();
    });

    it('rejects with the store\'s error', async () => {
        const store = createPrivateStore({ appFolder: 'w2f', userId: '42', fetchImpl: answer({ ok: false, error: 'Quota exceeded' }, { ok: false, status: 413 }) });

        await expect(store.set('prefs', {})).rejects.toThrow('Quota exceeded');
    });

    it('rejects when the answer isn\'t JSON', async () => {
        const fetchImpl = vi.fn(async () => ({ ok: true, json: async () => { throw new SyntaxError('bad'); } }));
        const store = createPrivateStore({ appFolder: 'w2f', userId: '42', fetchImpl });

        await expect(store.get('prefs')).rejects.toThrow('Private store unavailable.');
    });
});
