// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { createTransport } from '../efbx/transport';

const SITE = 'https://where2fly.test';
const reply = (headers = {}, body = {}, status = 200) => new Response(JSON.stringify(body), { status, headers });

let fetchMock;

beforeEach(() => {
    document.head.innerHTML = '<meta name="csrf-token" content="csrf-1">';
    window.history.replaceState(null, '', '/top?continent=EU');
    fetchMock = vi.fn(async () => reply());
    vi.stubGlobal('fetch', fetchMock);
});
afterEach(() => vi.unstubAllGlobals());

const create = (options = {}) => createTransport({ site: SITE, version: '1.0', ...options });
const sent = (call = 0) => ({ url: fetchMock.mock.calls[call][0], ...fetchMock.mock.calls[call][1] });

describe('pathOf', () => {
    it('takes both origins as ours, and nothing else', () => {
        const { pathOf } = create();

        expect(pathOf('/search?x=1#a')).toBe('/search?x=1#a');
        expect(pathOf(`${window.location.origin}/top`)).toBe('/top');
        expect(pathOf(`${SITE}/lists`)).toBe('/lists');
        expect(pathOf('https://other.test/top')).toBeNull();
        expect(pathOf('//other.test/top')).toBeNull();
    });
});

describe('request', () => {
    it('goes to the site with the app, token and CSRF headers, and never with cookies', async () => {
        await create({ token: 'abc' }).request('/api/scenery', { method: 'POST', credentials: 'include', headers: { Accept: 'application/json' } });

        expect(sent()).toMatchObject({ url: `${SITE}/api/scenery`, method: 'POST', credentials: 'omit' });
        expect(sent().headers).toMatchObject({ 'Accept': 'application/json', 'X-W2F-App': 'efbx/1.0', 'X-CSRF-TOKEN': 'csrf-1', 'Authorization': 'Bearer abc' });
    });

    it('sends other sites nothing of ours', async () => {
        const init = { headers: { Accept: 'application/json' } };
        await create({ token: 'abc' }).request('https://api.rainviewer.com/maps.json', init);

        expect(fetchMock).toHaveBeenCalledWith('https://api.rainviewer.com/maps.json', init);
    });

    it('names the page it comes from only once the app shows one', async () => {
        const transport = create();
        await transport.request('/a');
        transport.start();
        await transport.request('/b');

        expect(sent(0).headers['X-W2F-Page']).toBe('/');
        expect(sent(1).headers['X-W2F-Page']).toBe('/top?continent=EU');
    });

    it('picks its own session id, and takes another when the server gives one', async () => {
        fetchMock.mockResolvedValueOnce(reply({ 'X-W2F-Session': 's1' }));
        const transport = create();
        await transport.request('/a');
        await transport.request('/b');
        await transport.request('/c');

        expect(sent(0).headers['X-W2F-Session']).toMatch(/^[a-z0-9]{40}$/);
        expect(sent(1).headers['X-W2F-Session']).toBe('s1');
        expect(sent(2).headers['X-W2F-Session']).toBe('s1');
    });

    it('forgets a token the server rejects', async () => {
        const onTokenRejected = vi.fn();
        fetchMock.mockResolvedValueOnce(reply({ 'X-W2F-Token': 'invalid' }));
        const transport = create({ token: 'old', onTokenRejected });
        await transport.request('/a');
        await transport.request('/b');

        expect(onTokenRejected).toHaveBeenCalledOnce();
        expect(sent(1).headers).not.toHaveProperty('Authorization');
    });

    it('keeps a new login when the answer to the old token comes late', async () => {
        const onTokenRejected = vi.fn();
        let answer;
        fetchMock.mockReturnValueOnce(new Promise((resolve) => { answer = resolve; }));
        const transport = create({ token: 'old', onTokenRejected });
        const late = transport.request('/a');
        transport.setToken('new');
        answer(reply({ 'X-W2F-Token': 'invalid' }));
        await late;
        await transport.request('/b');

        expect(onTokenRejected).not.toHaveBeenCalled();
        expect(sent(1).headers.Authorization).toBe('Bearer new');
    });
});

describe('firstPage', () => {
    it('asks for the page as Inertia does', async () => {
        fetchMock.mockResolvedValueOnce(reply({ 'X-Inertia': 'true' }, { component: 'Top' }));

        expect(await create().firstPage('/top', 'v1')).toEqual({ component: 'Top' });
        expect(sent().url).toBe(`${SITE}/top`);
        expect(sent().headers).toMatchObject({ 'X-Inertia': 'true', 'X-Inertia-Version': 'v1' });
    });

    it('starts on the front page when the path leads to another site', async () => {
        fetchMock.mockResolvedValueOnce(reply({ 'X-Inertia': 'true' }));
        await create().firstPage('//other.test/top', 'v1');

        expect(sent().url).toBe(`${SITE}/`);
    });

    it.each([[{}, 502], [{ 'X-Inertia': 'true' }, 409]])('fails on an answer that is no page (%j, %i)', async (headers, status) => {
        fetchMock.mockResolvedValueOnce(reply(headers, {}, status));

        await expect(create().firstPage('/', 'v1')).rejects.toThrow(String(status));
    });
});

describe('connectInertia', () => {
    const connect = (client, options) => {
        const http = { getClient: () => client, setClient: vi.fn() };
        const transport = create(options);
        transport.connectInertia(http, (path) => `main.html#${path}`);

        return { transport, request: http.setClient.mock.calls[0][0].request };
    };

    it('sends visits to the site and shares the session with other requests', async () => {
        const client = { request: vi.fn(async () => ({ status: 200, headers: { 'x-w2f-session': 's2' } })) };
        const { transport, request } = connect(client, { token: 'abc' });
        await request({ url: `${window.location.origin}/lists`, headers: { 'X-Inertia': 'true' } });
        await transport.request('/a');

        expect(client.request.mock.calls[0][0]).toMatchObject({ url: `${SITE}/lists`, headers: { 'X-Inertia': 'true', 'Authorization': 'Bearer abc' } });
        expect(sent().headers['X-W2F-Session']).toBe('s2');
    });

    it('starts the app again where a new deploy makes a browser reload', async () => {
        const error = Object.assign(new Error('409'), { response: { status: 409, headers: { 'x-inertia-location': `${SITE}/scenery` } } });
        const { request } = connect({ request: async () => { throw error; } });

        await expect(request({ url: '/scenery' })).rejects.toBe(error);
        expect(error.response.headers['x-inertia-location']).toBe('main.html#/scenery');
    });

    it('leaves a redirect to another site, and a lost connection, as they are', async () => {
        const away = Object.assign(new Error('409'), { response: { headers: { 'x-inertia-location': 'https://ko-fi.com/x' } } });
        await expect(connect({ request: async () => { throw away; } }).request({ url: '/x' })).rejects.toBe(away);
        expect(away.response.headers['x-inertia-location']).toBe('https://ko-fi.com/x');

        const offline = new Error('offline');
        await expect(connect({ request: async () => { throw offline; } }).request({ url: '/x' })).rejects.toBe(offline);
    });
});
