// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';

import { hideOrigin } from '../efbx/analytics';
import { pathToVisit } from '../efbx/links';
import { loadPreferences } from '../efbx/preferences';
import { createShell, loadAppFolders, loadUserId, openStore } from '../efbx/shell';

const answer = (body) => vi.fn(async () => new Response(JSON.stringify(body)));
const offline = vi.fn(async () => { throw new Error('offline'); });

describe('getPosition', () => {
    const position = (top) => createShell({ top }).getPosition();
    const simStatus = { simConnected: true };

    it('reads the aircraft, also when its numbers are text', () => {
        expect(position({ simStatus, simData: { Latitude: '60.2', Longitude: '11.1', HeadingTrue: '190' } })).toEqual({ lat: 60.2, lon: 11.1, heading: 190 });
        expect(position({ simStatus, simData: { Latitude: 60.2, Longitude: 11.1 } })).toEqual({ lat: 60.2, lon: 11.1, heading: null });
    });

    it.each([
        ['no simulator', {}],
        ['an error', { simStatus, simData: { error: 'x' } }],
        ['a disconnected simulator', { simStatus: { simConnected: false }, simData: { Latitude: 60, Longitude: 11 } }],
        ['empty values', { simStatus, simData: { Latitude: '', Longitude: null } }],
        ['the main menu at 0,0', { simStatus, simData: { Latitude: 0, Longitude: 0 } }],
        ['the main menu at 0,90', { simStatus, simData: { Latitude: 0.0001, Longitude: 90 } }],
        ['an impossible place', { simStatus, simData: { Latitude: 95, Longitude: 11 } }],
    ])('has none for %s', (_, top) => expect(position(top)).toBeNull());

    it('survives a window it may not read', () => {
        const shell = createShell({ get top() { throw new Error('SecurityError'); } });

        expect(shell.getPosition()).toBeNull();
    });
});

describe('efbX telling the app', () => {
    it('tells each change between foreground and background once, until stopped', () => {
        const seen = vi.fn();
        const stop = createShell(window).onActiveChange(seen);
        const state = (active) => {
            document.dispatchEvent(new CustomEvent('efbxruntimestatechange', { detail: { active } }));
            window.dispatchEvent(new MessageEvent('message', { data: { type: 'efbx:runtime-state', active } }));
        };
        state(false);
        state(true);
        stop();
        state(false);

        expect(seen.mock.calls).toEqual([[false], [true]]);
    });

    it('hands its state to efbX and takes it back', () => {
        const win = {};
        const restore = vi.fn();
        createShell(win).registerLifecycle({ capture: () => ({ path: '/top' }), restore });
        win.efbxLifecycle.restoreState(null);
        win.efbxLifecycle.restoreState({ path: '/lists' });

        expect(win.efbxLifecycle.captureState()).toEqual({ path: '/top' });
        expect(restore.mock.calls).toEqual([[{ path: '/lists' }]]);
    });
});

it('opens another efbX app with its parameters, in the order efbX takes them', () => {
    const openApp = vi.fn();
    createShell({ top: { openApp } }).openApp('windyPRO', 'icao=EGLL');

    expect(openApp).toHaveBeenCalledExactlyOnceWith('windyPRO', false, false, false, null, 'icao=EGLL');
});

describe('the private store key', () => {
    it('needs the folder and the user', async () => {
        expect(await loadAppFolders('http://efbx/efbx_dev_w2f/main.html', answer({ appfolder: 'w2f' }))).toEqual(['w2f', 'efbx_dev_w2f']);
        expect(await loadAppFolders('http://efbx/w2f/main.html', answer({ appfolder: 'w2f' }))).toEqual(['w2f']);
        expect(await loadAppFolders('http://efbx/w2f/main.html', offline)).toEqual(['w2f']);
        expect(await loadAppFolders('http://efbx/main.html', offline)).toEqual([]);
        expect(await loadUserId({}, answer({ root: { loggedInUserID: 42 } }))).toBe('42');
        expect(await loadUserId({ userID: 7 }, offline)).toBe('7');
        expect(await loadUserId({}, answer({ root: { loggedInUserID: ' ' } }))).toBeNull();
    });

    // As DevEnv answers: config.json has the name without its prefix
    const devEnv = (status = 404, error = 'app_not_installed') => vi.fn(async (url, { body }) => {
        const known = JSON.parse(body).appFolder === 'efbx_dev_w2f';

        return { ok: known, status: known ? 200 : status, json: async () => (known ? { ok: true, found: true, value: 'abc' } : { ok: false, error }) };
    });

    it('uses the folder efbX knows', async () => {
        const store = await openStore({ appFolders: ['w2f', 'efbx_dev_w2f'], userId: '42', fetchImpl: devEnv() });

        expect(await store.get('token')).toBe('abc');
    });

    it('stays with the first folder when the store only fails for now', async () => {
        const store = await openStore({ appFolders: ['w2f', 'efbx_dev_w2f'], userId: '42', fetchImpl: devEnv(500, 'busy') });

        await expect(store.get('token')).rejects.toThrow('busy');
    });

    it('falls back to memory without a user or a folder efbX knows, and says so', async () => {
        const warn = vi.spyOn(console, 'warn').mockImplementation(() => {});

        for (const options of [{ appFolders: [], userId: '42' }, { appFolders: ['w2f'], userId: null }, { appFolders: ['w2f'], userId: '42', fetchImpl: devEnv() }]) {
            const store = await openStore(options);
            await store.set('token', 'abc');

            expect(await store.get('token')).toBe('abc');
        }

        expect(warn).toHaveBeenCalledTimes(3);
        warn.mockRestore();
    });
});

describe('preferences', () => {
    afterEach(() => vi.useRealTimers());

    it('reads at once and writes changes together, without the large caches', async () => {
        vi.useFakeTimers();
        const store = { get: async () => ({ theme: 'dark' }), set: vi.fn(async () => {}) };
        const preferences = await loadPreferences(store);
        preferences.setItem('theme', 'light');
        preferences.setItem('zoom', 4);
        preferences.setItem('lists', 'x'.repeat(9000));

        expect(preferences.getItem('zoom')).toBe('4');
        expect(preferences.getItem('missing')).toBeNull();
        vi.advanceTimersByTime(1000);
        expect(store.set.mock.calls).toEqual([['preferences', { theme: 'light', zoom: '4' }]]);
        expect(preferences.getItem('lists')).toHaveLength(9000);
    });

    it('does not write over preferences it could not read', async () => {
        vi.useFakeTimers();
        const store = { get: async () => { throw new Error('busy'); }, set: vi.fn(async () => {}) };
        const preferences = await loadPreferences(store);
        preferences.setItem('theme', 'light');
        vi.advanceTimersByTime(5000);
        preferences.flush();

        expect(preferences.getItem('theme')).toBe('light');
        expect(store.set).not.toHaveBeenCalled();
    });
});

describe('pathToVisit', () => {
    const pathOf = (url) => (url.startsWith(window.location.origin) ? url.slice(window.location.origin.length) : null);
    const click = (html, init = {}) => {
        document.body.innerHTML = html;
        let path;
        document.body.addEventListener('click', (event) => { path = pathToVisit(event, pathOf); event.preventDefault(); }, { once: true });
        document.body.querySelector('i').dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true, ...init }));

        return path;
    };

    it('takes a plain link to one of our pages', () => expect(click('<a href="/logout"><i></i></a>')).toBe('/logout'));

    it.each([
        ['another site', '<a href="https://ko-fi.com/x"><i></i></a>'],
        ['a new window', '<a href="/api" target="_blank"><i></i></a>'],
        ['a download', '<a href="/file" download><i></i></a>'],
        ['a place on the page', '<a href="#top"><i></i></a>'],
        ['no link', '<p><i></i></p>'],
    ])('leaves %s alone', (_, html) => expect(click(html)).toBeNull());

    it('leaves a click with a modifier key alone', () => expect(click('<a href="/top"><i></i></a>', { ctrlKey: true })).toBeNull());
});

describe('hideOrigin', () => {
    it('sends paths, never the address efbX runs on', () => {
        const origin = 'http://192.168.1.20:8080';
        const filter = hideOrigin((type, payload) => payload, origin);

        expect(filter('event', { hostname: '192.168.1.20', url: `${origin}/top`, referrer: `${origin}/search` }))
            .toEqual({ hostname: 'efbx', url: '/top', referrer: '/search' });
        expect(hideOrigin(() => null, origin)('event', {})).toBeNull();
    });
});
