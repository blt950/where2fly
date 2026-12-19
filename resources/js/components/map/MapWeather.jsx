import { useEffect } from 'react';

import { useMapGL } from '../context/MapGLContext';
import { getHost } from '../host/host';
import { AIRPORT_SOURCES, hitId } from '../utils/airportLayerSpec';
import { beneath, TERMINATOR_LAYER } from './mapConfig';
import { removeSourceLayer } from './mapLayers';

const SOURCE = 'weather';
const LAYER = 'weather-radar';
const INDEX_URL = 'https://api.rainviewer.com/public/weather-maps.json';

// RainViewer publishes a new radar frame roughly every 10 minutes.
const REFRESH_MS = 5 * 60 * 1000;

// RainViewer serves a literal "Zoom Level Not Supported" PNG above tile z7
const MAX_TILE_ZOOM = 7;

// Two levels of overzoom still reads as radar; beyond that it is misleading mush, so the layer
// switches itself off and comes back on the way down. maxzoom is exclusive.
const MAX_LAYER_ZOOM = 9;

// 512px tiles, color scheme 8 (Dark Sky — built for dark basemaps), smoothed, snow shown.
const frameTiles = (host, path) => [`${host}${path}/512/{z}/{x}/{y}/8/1_1.png`];

// The newest available frame: nowcast when RainViewer is publishing one, else the latest past.
const latestFrame = (index) => {
    const radar = index?.radar ?? {};
    const frames = [...(radar.past ?? []), ...(radar.nowcast ?? [])];

    return frames.length ? frames[frames.length - 1].path : null;
};

const MapWeather = ({ onStatus }) => {

    const map = useMapGL();

    useEffect(() => {
        let cancelled = false;
        let timer = null;
        let currentPath = null;
        let dataStatus = 'loading';
        let active = true;

        const publish = () => {
            if (!cancelled) { onStatus(dataStatus); }
        };

        const apply = (index) => {
            const path = latestFrame(index);

            if (cancelled || !path) {
                dataStatus = 'error';
                publish();

                return;
            }

            if (path === currentPath) {
                return;
            }

            currentPath = path;
            const tiles = frameTiles(index.host, path);

            // setTiles swaps the frame in place; rebuilding the source would flash the layer.
            if (map.getSource(SOURCE)) {
                map.getSource(SOURCE).setTiles(tiles);

                return;
            }

            map.addSource(SOURCE, {
                type: 'raster',
                tiles,
                tileSize: 512,
                maxzoom: MAX_TILE_ZOOM,
                attribution: '<a href="https://www.rainviewer.com/" target="_blank">RainViewer</a>',
            });

            // Above the basemap and terrain, below the night shading and every airport layer —
            // so ICAO labels always stay legible over rain.
            map.addLayer({
                id: LAYER,
                type: 'raster',
                source: SOURCE,
                maxzoom: MAX_LAYER_ZOOM,
                paint: { 'raster-opacity': 0.3 },
            }, beneath(map, [TERMINATOR_LAYER, hitId(AIRPORT_SOURCES.results)]));
        };

        const refresh = () => {
            fetch(INDEX_URL, { cache: 'no-store' })
                .then((response) => response.json())
                .then(apply)
                .catch(() => {
                    if (!currentPath) { dataStatus = 'error'; }
                    publish();
                });
        };

        const onSourceData = (event) => {
            if (event.sourceId === SOURCE && event.isSourceLoaded) {
                dataStatus = 'live';
                publish();
            }
        };

        const onSourceError = (event) => {
            if (event.sourceId === SOURCE) {
                dataStatus = 'error';
                publish();
            }
        };

        map.on('sourcedata', onSourceData);
        map.on('error', onSourceError);

        publish();
        refresh();
        timer = setInterval(() => { if (active) { refresh(); } }, REFRESH_MS);

        // efbX keeps apps alive in the background: no requests there, and a new frame on return
        const stopWatching = getHost().onActiveChange((next) => {
            if (next && !active) { refresh(); }
            active = next;
        });

        return () => {
            cancelled = true;
            clearInterval(timer);
            stopWatching();
            map.off('sourcedata', onSourceData);
            map.off('error', onSourceError);

            removeSourceLayer(map, LAYER, SOURCE);

            onStatus('loading');
        };
    }, [map, onStatus]);

    return null;
};

export default MapWeather;
