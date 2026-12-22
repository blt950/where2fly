// @vitest-environment jsdom
import { cleanup, render } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { MapContext } from '../components/context/MapContext';
import { MapGLContext } from '../components/context/MapGLContext';
import { MapLayoutContext } from '../components/context/MapLayoutContext';
import MapCamera from '../components/map/MapCamera';
import MapRoute from '../components/map/MapRoute';

const AIRPORTS = { ENGM: { icao: 'ENGM', lon: '11.1', lat: '60.2' }, EGLL: { icao: 'EGLL', lon: '-0.46', lat: '51.5' } };
const findAirport = (icao) => AIRPORTS[icao];
const INSETS = { top: 0, right: 0, bottom: 300, left: 0 };
const getInsets = () => INSETS;

let map;
let reducedMotion;
let frames;

const fakeMap = () => {
    const sources = new Map();
    const layers = new Map();
    const listeners = new Map();

    return {
        sources,
        layers,
        listeners,
        addSource: (id, spec) => sources.set(id, spec),
        addLayer: (layer) => layers.set(layer.id, layer),
        removeSource: (id) => sources.delete(id),
        removeLayer: (id) => layers.delete(id),
        getSource: (id) => sources.get(id),
        getLayer: (id) => layers.get(id),
        getContainer: () => ({ clientWidth: 1000, clientHeight: 1000 }),
        cameraForBounds: vi.fn(() => ({ zoom: 4.9, bearing: 0 })),
        setPaintProperty: vi.fn(),
        once: (event, handler) => listeners.set(event, handler),
        off: (event) => listeners.delete(event),
        // As MapLibre does under reduced motion: it lands inside the call
        flyTo: vi.fn(() => { if (reducedMotion) { listeners.get('moveend')?.(); } }),
        easeTo: vi.fn(),
    };
};

const inMap = (child) => (
    <MapGLContext.Provider value={map}>
        <MapLayoutContext.Provider value={{ getInsets }}>
            <MapContext.Provider value={{ findAirport }}>{child}</MapContext.Provider>
        </MapLayoutContext.Provider>
    </MapGLContext.Provider>
);

beforeEach(() => {
    map = fakeMap();
    reducedMotion = false;
    frames = [];
    vi.stubGlobal('matchMedia', () => ({ matches: reducedMotion }));
    vi.stubGlobal('requestAnimationFrame', (callback) => frames.push(callback));
    vi.stubGlobal('cancelAnimationFrame', vi.fn());
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

describe('MapRoute', () => {
    const route = (props = {}) => inMap(<MapRoute departure="ENGM" arrival="EGLL" color="#ddb81c" {...props} />);
    const ends = () => {
        const line = map.sources.get('route').data.geometry.coordinates;
        return [line[0], line.at(-1)].map(([lon, lat]) => [Number(lon.toFixed(2)), Number(lat.toFixed(2))]);
    };

    it('draws from the departure to the arrival, or back when reversed', () => {
        const { rerender } = render(route());
        expect(ends()).toEqual([[11.1, 60.2], [-0.46, 51.5]]);

        rerender(route({ reverseDirection: true }));
        expect(ends()).toEqual([[-0.46, 51.5], [11.1, 60.2]]);
    });

    it('frames the route in the uncovered area, on a whole zoom level', () => {
        render(route());

        const [{ zoom, offset }] = map.flyTo.mock.calls[0];
        expect(zoom).toBe(4);
        expect(offset).toEqual([0, -150]);
    });

    it('draws the line on once the camera has landed, then leaves it whole', () => {
        render(route());
        expect(frames).toHaveLength(0);

        map.listeners.get('moveend')();
        frames.shift()(0);
        expect(map.setPaintProperty).toHaveBeenLastCalledWith('route-line', 'line-gradient', expect.any(Array));

        frames.shift()(60_000);
        expect(map.setPaintProperty).toHaveBeenLastCalledWith('route-line', 'line-gradient', undefined);
        expect(frames).toHaveLength(0);
    });

    it('shows the whole line at once under reduced motion, where flying lands immediately', () => {
        reducedMotion = true;
        render(route());

        expect(map.setPaintProperty).toHaveBeenCalledExactlyOnceWith('route-line', 'line-gradient', undefined);
        expect(frames).toHaveLength(0);
    });

    it('draws nothing until both airports are known, and cleans up after itself', () => {
        const { unmount } = render(route({ arrival: 'ZZZZ' }));
        expect(map.sources.size).toBe(0);
        unmount();

        render(route()).unmount();
        expect([map.sources.size, map.layers.size, map.listeners.size]).toEqual([0, 0, 0]);
    });
});

describe('MapCamera', () => {
    const camera = { type: 'view', view: { center: [10, 50], zoom: 5 } };

    it('leaves the first scene alone, then moves once per new scene into the uncovered area', () => {
        const { rerender } = render(inMap(<MapCamera camera={camera} sceneVersion={1} />));
        rerender(inMap(<MapCamera camera={{ ...camera, view: { center: [0, 0], zoom: 6 } }} sceneVersion={1} />));
        expect(map.easeTo).not.toHaveBeenCalled();

        rerender(inMap(<MapCamera camera={camera} sceneVersion={2} />));
        expect(map.easeTo).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ zoom: 5, offset: [0, -150] }));
    });

    it('leaves a scene that fits its airports to MapBound', () => {
        const { rerender } = render(inMap(<MapCamera camera={camera} sceneVersion={1} />));
        rerender(inMap(<MapCamera camera={{ type: 'fit' }} sceneVersion={2} />));

        expect(map.easeTo).not.toHaveBeenCalled();
    });
});
