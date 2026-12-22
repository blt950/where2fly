// @vitest-environment jsdom
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

import { setHost } from '../components/host/host';
import { createTransport } from '../efbx/transport';
import { trackExternalLinks } from '../tracking/externalLinks';

const click = (href) => {
    document.body.innerHTML = `<a href="${href}"><i></i></a>`;
    // jsdom can't navigate
    document.querySelector('a').addEventListener('click', (event) => event.preventDefault());
    document.querySelector('i').click();
};

beforeAll(() => trackExternalLinks());
beforeEach(() => { window.umami = { track: vi.fn() }; });
afterEach(() => { setHost({}); delete window.umami; });

describe('trackExternalLinks', () => {
    it('reports only the domain of a link to another site', () => {
        click('https://ko-fi.com/X7X21V3MEX?a=1');
        expect(window.umami.track).toHaveBeenCalledExactlyOnceWith('External Link Click', { url: 'ko-fi.com' });
    });

    it('leaves links to our own pages alone, and does nothing without umami', () => {
        click(`${window.location.origin}/api`);
        click('/api');
        expect(window.umami.track).not.toHaveBeenCalled();

        delete window.umami;
        expect(() => click('https://ko-fi.com/')).not.toThrow();
    });

    it('knows our site as ours in efbX too, which runs on another origin', () => {
        const { pathOf } = createTransport({ site: 'https://w2f.test', version: '1' });
        setHost({ isOurs: (url) => pathOf(url) !== null });

        click('https://w2f.test/api');
        click(`${window.location.origin}/api`);
        expect(window.umami.track).not.toHaveBeenCalled();

        click('https://ko-fi.com/');
        expect(window.umami.track).toHaveBeenCalledOnce();
    });
});
