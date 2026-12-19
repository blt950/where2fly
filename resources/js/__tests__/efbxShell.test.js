// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';

import { hideOrigin } from '../efbx/analytics';
import { pathToVisit } from '../efbx/links';
import { loadPreferences } from '../efbx/preferences';
import { createShell, loadAppFolder, loadUserId, openStore } from '../efbx/shell';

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
        expect(shell.canOpenApp()).toBe(false);
    });
});

describe('efbX calls', () => {
    it('opens another app only where efbX can', () => {
        const openApp = vi.fn();
        const shell = createShell({ top: { openApp } });
        shell.openApp('simbrief');

        expect(shell.canOpenApp()).toBe(true);
        expect(openApp).toHaveBeenCalledWith('simbrief', false);
        expect(createShell({ top: {} }).canOpenApp()).toBe(false);
    });

    it('asks in efbX\'s own dialog, and goes on only when confirmed', () => {
        const top = { showNotifMain: vi.fn(), hideNotifMain: vi.fn() };
        const onConfirm = vi.fn();
        createShell({ top }).ask({ title: 'Navigraph', text: 'Not in efbX', action: 'Open' }, onConfirm);
        const [title, text, input, location, action, callback, noClose] = top.showNotifMain.mock.calls[0];

        expect([title, text, input, location, action, noClose]).toEqual(['Navigraph', 'Not in efbX', false, '/', 'Open', false]);
        expect(onConfirm).not.toHaveBeenCalled();

        top[callback]();
        expect(onConfirm).toHaveBeenCalledOnce();
        expect(top.hideNotifMain).toHaveBeenCalledOnce();
        expect(top).not.toHaveProperty(callback);
    });

    it('opens a link as a click on it would', () => {
        const clicked = vi.fn((event) => { event.preventDefault(); return event.target; });
        document.addEventListener('click', clicked, { once: true });
        createShell(window).openLink('https://charts.navigraph.com/airport/ENGM');

        expect(clicked.mock.results[0].value).toMatchObject({ href: 'https://charts.navigraph.com/airport/ENGM', target: '_blank' });
        expect(document.querySelector('a[href*="navigraph"]')).toBeNull();
    });

    it('asks in a plain dialog where efbX has none', () => {
        const confirm = vi.fn().mockReturnValueOnce(false).mockReturnValueOnce(true);
        const onConfirm = vi.fn();
        const shell = createShell({ top: {}, confirm });
        shell.ask({ text: 'Not in efbX' }, onConfirm);
        expect(onConfirm).not.toHaveBeenCalled();
        shell.ask({ text: 'Not in efbX' }, onConfirm);
        expect(onConfirm).toHaveBeenCalledOnce();
    });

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

describe('the private store key', () => {
    it('needs the folder and the user', async () => {
        expect(await loadAppFolder('http://efbx/main.html', answer({ appfolder: 'w2f' }))).toBe('w2f');
        expect(await loadAppFolder('http://efbx/main.html', offline)).toBeNull();
        expect(await loadUserId({}, answer({ root: { loggedInUserID: 42 } }))).toBe('42');
        expect(await loadUserId({ userID: 7 }, offline)).toBe('7');
        expect(await loadUserId({}, answer({ root: { loggedInUserID: ' ' } }))).toBeNull();
    });

    it('falls back to memory without them', async () => {
        const store = openStore({ appFolder: null, userId: '42' });
        await store.set('token', 'abc');

        expect(await store.get('token')).toBe('abc');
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
