// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';

import { MapLayoutContext } from '../components/context/MapLayoutContext';

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { nav: { info: [], version: 'v1' } } }),
    Link: ({ children, href }) => <a href={href}>{children}</a>,
}));

const { default: Footer } = await import('../components/shell/Footer');

let resize;
let fits;

// jsdom has no layout: the credits land below the links when they don't fit, unless taken out
beforeEach(() => {
    fits = true;
    vi.stubGlobal('ResizeObserver', class {
        constructor(callback) { resize = callback; }
        observe() {}
        disconnect() {}
    });
    vi.spyOn(HTMLElement.prototype, 'offsetHeight', 'get').mockReturnValue(20);
    vi.spyOn(HTMLElement.prototype, 'offsetTop', 'get').mockImplementation(function () {
        return this.id === 'map-attribution' && !fits && !this.closest('.credits-apart') ? 20 : 0;
    });
});
afterEach(() => { cleanup(); vi.restoreAllMocks(); vi.unstubAllGlobals(); });

const toggle = () => screen.queryByRole('button', { name: 'Map credits' });
const footer = (layout = {}) => (
    <MapLayoutContext.Provider value={{ compact: false, registerFooter: () => {}, ...layout }}><Footer /></MapLayoutContext.Provider>
);

it('moves the credits behind the button only while they do not fit beside the links', () => {
    render(footer());
    expect(toggle()).toBeNull();

    fits = false;
    act(() => resize());
    expect(toggle()).toBeTruthy();
    // Measuring again while they are out must not put them back
    act(() => resize());
    expect(toggle()).toBeTruthy();

    fireEvent.click(toggle());
    expect(toggle().getAttribute('aria-expanded')).toBe('true');
    expect(document.querySelector('footer').className).toContain('open');
    fireEvent.pointerDown(document.querySelector('#map-attribution'));
    expect(toggle().getAttribute('aria-expanded')).toBe('true');
    fireEvent.pointerDown(document.body);
    expect(toggle().getAttribute('aria-expanded')).toBe('false');

    fits = true;
    act(() => resize());
    expect(toggle()).toBeNull();
});

it('always has the button on the compact layout', () => {
    render(footer({ compact: true }));
    expect(toggle()).toBeTruthy();
});
