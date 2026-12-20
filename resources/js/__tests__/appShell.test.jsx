// @vitest-environment jsdom
import { useEffect } from 'react';
import { act, cleanup, render } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

let page = { url: '/top', props: {} };
const mapViewMounts = vi.fn();
const mapViewRenders = [];
const router = { push: vi.fn(), replace: vi.fn(), visit: vi.fn() };
let mapProps;

vi.mock('@inertiajs/react', () => ({ usePage: () => page, router }));
vi.mock('../components/shell/Menu', () => ({ default: () => null }));
vi.mock('../components/utils/tooltips', () => ({ installTooltips: () => () => {} }));
let notices = [];
vi.mock('../components/shell/Alerts', () => ({ default: (props) => { notices = props.notices; return null; } }));
vi.mock('../components/shell/BottomNav', () => ({ default: () => <nav data-testid="bottom-nav" /> }));
vi.mock('../components/shell/Footer', () => ({ default: () => null }));
vi.mock('../components/shell/MapHint', () => ({ default: () => <div data-testid="hint" /> }));
vi.mock('../components/map/MapView', () => ({
    default: function MapViewStub(props) {
        mapProps = props;
        mapViewRenders.push({ version: props.state.sceneVersion, camera: props.state.camera, focus: props.state.focusAirport, card: props.state.showAirportIdCard });
        useEffect(() => { mapViewMounts(); }, []);
        return null;
    },
}));

const { default: AppShell } = await import('../components/shell/AppShell');
const { useShellMap } = await import('../components/shell/ShellMapContext');
const { restoreSelectionInPlace } = await import('../components/shell/useSelection');

const WORLD = { type: 'view', view: { center: [0, 30], zoom: 2 } };
const EUROPE = { type: 'view', view: { center: [15, 55], zoom: 4 } };

const TopPage = () => null;
TopPage.mapScene = ({ continent }) => ({ camera: continent ? EUROPE : WORLD });
TopPage.showMapHint = false;

const OtherPage = () => null;

// Inertia hands the layout a new page object on every visit, and new props unless a client-side
// visit keeps them
const visit = (url, props = {}) => { page = { url, props }; };
const last = () => mapViewRenders.at(-1);

// jsdom answers media queries for a fixed 1024px window, which is the drawer layout
const resizeTo = (width) => vi.stubGlobal('matchMedia', (query) => ({
    matches: width <= Number(query.match(/max-width: ([\d.]+)px/)?.[1]) && !query.includes('landscape'),
    addEventListener: () => {},
    removeEventListener: () => {},
}));

beforeEach(() => {
    resizeTo(1280);
    vi.stubGlobal('ResizeObserver', class { observe() {} unobserve() {} disconnect() {} });
    window.history.replaceState(null, '', '/');
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
    mapViewMounts.mockClear();
    mapViewRenders.length = 0;
    Object.values(router).forEach((fn) => fn.mockClear());
});

describe('AppShell', () => {
    it.each([[1199, true], [1200, false]])('at %ipx, has the drawer and the bottom nav: %s', (width, drawer) => {
        resizeTo(width);
        visit('/top');
        const { queryByTestId } = render(<AppShell><TopPage /></AppShell>);

        expect(document.body.classList.contains('shell-compact')).toBe(drawer);
        expect(queryByTestId('bottom-nav') !== null).toBe(drawer);
    });

    it('brings a collapsed drawer back for a new alert, once', () => {
        resizeTo(1199);
        visit('/scenery', { alerts: { messages: [] } });
        const { container, rerender } = render(<AppShell><OtherPage /></AppShell>);
        const handle = () => container.querySelector('.drawer-handle').getAttribute('aria-label');
        const collapse = () => act(() => mapProps.onBackgroundClick());
        collapse();
        expect(handle()).toContain('collapsed');

        const alerts = { messages: [{ key: 'error', variant: 'danger', text: 'Please verify your account first.' }] };
        visit('/scenery', { alerts });
        rerender(<AppShell><OtherPage /></AppShell>);
        expect(handle()).toContain('half open');

        // The same answer, e.g. with an airport selected since
        collapse();
        visit('/scenery?airport=EGLL', { alerts });
        rerender(<AppShell><OtherPage /></AppShell>);
        expect(handle()).toContain('collapsed');
    });

    it('collapses the drawer again after a card opened from the map, on a page that opens it fully', () => {
        const ListsPage = () => null;
        ListsPage.drawer = 'full';
        resizeTo(1199);
        visit('/lists');
        const { container, rerender } = render(<AppShell><ListsPage /></AppShell>);
        const handle = () => container.querySelector('.drawer-handle').getAttribute('aria-label');
        const go = (url) => { visit(url); rerender(<AppShell><ListsPage /></AppShell>); };
        expect(handle()).toContain('fully open');
        act(() => mapProps.onBackgroundClick());

        act(() => mapProps.actions.setFocusAirport('ESSA'));
        go('/lists?airport=ESSA');
        act(() => mapProps.actions.set({ showAirportIdCard: 7 }));
        expect(handle()).toContain('half open');

        // Tapping the selected airport again brings its card back
        act(() => mapProps.onBackgroundClick());
        act(() => mapProps.actions.setFocusAirport('ESSA'));
        expect(handle()).toContain('half open');

        go('/lists');
        expect(handle()).toContain('collapsed');
    });

    it('keeps one map across visits and hands it each page\'s scene', () => {
        visit('/top', { continent: null });
        const { rerender } = render(<AppShell><TopPage {...page.props} /></AppShell>);

        visit('/top/EU', { continent: 'EU' });
        rerender(<AppShell><TopPage {...page.props} /></AppShell>);

        expect(mapViewMounts).toHaveBeenCalledTimes(1);
        expect(last()).toMatchObject({ camera: EUROPE, version: 2 });
    });

    it('starts a new scene only when its content changes, not on every visit', () => {
        visit('/top/EU', { continent: 'EU' });
        const { rerender } = render(<AppShell><TopPage {...page.props} /></AppShell>);

        // A restored history entry: new props objects, same content
        visit('/top/EU', { continent: 'EU' });
        rerender(<AppShell><TopPage {...page.props} /></AppShell>);
        expect(last().version).toBe(1);

        visit('/top/EU', { continent: null });
        rerender(<AppShell><TopPage {...page.props} /></AppShell>);
        expect(last().version).toBe(2);
    });

    it('leaves the map as it was for a page that keeps it', () => {
        const TextPage = () => null;
        TextPage.keepsMap = true;

        visit('/top/EU', { continent: 'EU' });
        const { rerender } = render(<AppShell><TopPage {...page.props} /></AppShell>);

        visit('/changelog', { html: '<p>notes</p>' });
        rerender(<AppShell><TextPage {...page.props} /></AppShell>);

        expect(last()).toMatchObject({ camera: EUROPE, version: 1 });
    });

    it('falls back to the default scene for pages without one', () => {
        visit('/elsewhere');
        render(<AppShell><OtherPage /></AppShell>);

        expect(last().camera).toEqual({ type: 'saved' });
    });

    it('shows the map hint unless the page opts out', () => {
        visit('/top');
        const top = render(<AppShell><TopPage /></AppShell>);
        expect(top.queryByTestId('hint')).toBeNull();
        cleanup();

        visit('/elsewhere');
        const other = render(<AppShell><OtherPage /></AppShell>);
        expect(other.queryByTestId('hint')).not.toBeNull();
    });

    describe('the selected airport', () => {
        it('comes from the URL, so a link opens it and Back clears it', () => {
            visit('/top?airport=ESSA', { continent: null });
            const { rerender } = render(<AppShell><TopPage {...page.props} /></AppShell>);
            expect(last().focus).toBe('ESSA');

            // The map opens the card for the focused airport
            act(() => mapProps.actions.set({ showAirportIdCard: 7 }));

            // Back: the previous entry, same scene, no selection, so the card closes too
            visit('/top', { continent: null });
            rerender(<AppShell><TopPage {...page.props} /></AppShell>);
            expect(last()).toMatchObject({ focus: null, card: null, version: 1 });
        });

        it('is written to the URL: opening pushes a history entry, switching and closing replace it', () => {
            visit('/top?continent=x&b%5B%5D=1');
            const { rerender } = render(<AppShell><TopPage /></AppShell>);

            act(() => mapProps.actions.setFocusAirport('ESSA'));
            expect(router.push).toHaveBeenCalledWith(expect.objectContaining({ url: '/top?continent=x&b%5B%5D=1&airport=ESSA', preserveState: true }));

            visit('/top?continent=x&b%5B%5D=1&airport=ESSA');
            rerender(<AppShell><TopPage /></AppShell>);

            act(() => mapProps.actions.setFocusAirport('ENGM'));
            expect(router.replace).toHaveBeenLastCalledWith(expect.objectContaining({ url: '/top?continent=x&b%5B%5D=1&airport=ENGM' }));

            act(() => mapProps.actions.setFocusAirport(null));
            expect(router.replace).toHaveBeenLastCalledWith(expect.objectContaining({ url: '/top?continent=x&b%5B%5D=1' }));
            expect(router.push).toHaveBeenCalledTimes(1);
        });

        it('marks the entry opening a card pushed, and closing steps back off it instead of leaving a dead Back', () => {
            const back = vi.spyOn(window.history, 'back').mockImplementation(() => {});
            visit('/top');
            const { rerender } = render(<AppShell><TopPage /></AppShell>);

            act(() => mapProps.actions.setFocusAirport('ESSA'));
            const { props } = router.push.mock.calls[0][0];
            expect(props({ continent: null })).toEqual({ continent: null, selectionPushed: true });

            // Opening also tags the page's own entry, so stepping between the two keeps the page
            expect(router.replace.mock.calls[0][0].props({ continent: null })).toEqual({ continent: null, selectionOrigin: expect.any(String) });
            router.replace.mockClear();

            visit('/top?airport=ESSA', { selectionPushed: true });
            rerender(<AppShell><TopPage /></AppShell>);
            act(() => mapProps.actions.setFocusAirport(null));

            expect(back).toHaveBeenCalledTimes(1);
            expect(router.replace).not.toHaveBeenCalled();
            back.mockRestore();
        });

        it('steps between a page and its card entry in place, ahead of Inertia\'s own restore', () => {
            const inertia = vi.fn();
            restoreSelectionInPlace();
            window.addEventListener('popstate', inertia);
            page = { component: 'Top', url: '/top?airport=ESSA', props: { selectionOrigin: 'o1', selectionPushed: true } };
            render(<AppShell><TopPage /></AppShell>);

            const pop = (state) => act(() => { window.dispatchEvent(new PopStateEvent('popstate', { state })); });

            pop({ page: { component: 'Top', url: '/top', props: { selectionOrigin: 'o1' } } });
            expect(inertia).not.toHaveBeenCalled();
            const restored = router.replace.mock.calls[0][0];
            expect(restored).toMatchObject({ url: '/top', preserveState: true });
            expect(restored.props({ continent: 'EU', selectionOrigin: 'o1', selectionPushed: true }))
                .toEqual({ continent: 'EU', selectionOrigin: 'o1', selectionPushed: false });

            // Another page's entry, even at the same URL (Randomise), is Inertia's to restore
            pop({ page: { component: 'Top', url: '/top', props: {} } });
            expect(inertia).toHaveBeenCalledTimes(1);
            window.removeEventListener('popstate', inertia);
        });

        it('replaces the entry when closing a card that came with the URL', () => {
            const back = vi.spyOn(window.history, 'back').mockImplementation(() => {});
            visit('/top?airport=ESSA');
            render(<AppShell><TopPage /></AppShell>);

            act(() => mapProps.actions.setFocusAirport(null));

            expect(back).not.toHaveBeenCalled();
            expect(router.replace).toHaveBeenCalledWith(expect.objectContaining({ url: '/top' }));
            back.mockRestore();
        });

        it('hides the map hint, which would lie over its card', () => {
            visit('/scenery');
            const { queryByTestId } = render(<AppShell><OtherPage {...page.props} /></AppShell>);
            expect(queryByTestId('hint')).not.toBeNull();

            act(() => mapProps.actions.setShowAirportIdCard(7));
            expect(queryByTestId('hint')).toBeNull();
        });

        it('is the same selection pages get from the shell context', () => {
            let shell;
            const Probe = () => { shell = useShellMap(); return null; };

            visit('/top?airport=ESSA');
            render(<AppShell><Probe /></AppShell>);

            expect(shell.focusAirport).toBe('ESSA');
            act(() => shell.setFocusAirport('ENGM'));
            expect(router.replace).toHaveBeenCalledWith(expect.objectContaining({ url: '/top?airport=ENGM' }));
        });
    });

    it('announces a new page and moves focus to the panel, but not for a filter or a selection', async () => {
        const live = () => document.querySelector('[aria-live="polite"]').textContent;
        const settle = () => new Promise((resolve) => setTimeout(resolve, 0));
        document.title = 'Where2Fly | Top List';

        visit('/top', { continent: null });
        const { rerender } = render(<AppShell><TopPage {...page.props} /></AppShell>);

        // Same page, same title: a filter and a selection
        visit('/top/EU?airport=ESSA', { continent: 'EU' });
        rerender(<AppShell><TopPage {...page.props} /></AppShell>);
        document.title = 'Where2Fly | Top List';
        await settle();
        expect(live()).toBe('');

        // The next page's <Head> sets its title after the visit has rendered
        visit('/changelog');
        rerender(<AppShell><OtherPage /></AppShell>);
        document.title = 'Where2Fly | Changelog';
        await vi.waitFor(() => expect(live()).toBe('Where2Fly | Changelog'));
        expect(document.activeElement.tagName).toBe('MAIN');
    });

    it('says once, in the alerts, that an airport could not be found, until the next page or airport', () => {
        const OtherPageToo = () => null;
        visit('/scenery');
        const { rerender } = render(<AppShell><OtherPage /></AppShell>);

        act(() => mapProps.onAirportNotFound('ZZZZ'));
        expect(notices).toEqual([expect.objectContaining({ variant: 'warning', text: expect.stringContaining('ZZZZ') })]);

        act(() => mapProps.actions.set({ focusAirport: 'ENGM' }));
        expect(notices).toEqual([]);

        act(() => mapProps.onAirportNotFound('YYYY'));
        page = { url: '/top', component: 'Top', props: {} };
        rerender(<AppShell><OtherPageToo /></AppShell>);
        expect(notices).toEqual([]);
    });
});
