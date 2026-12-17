import { useEffect } from 'react';
import * as maplibregl from 'maplibre-gl';

import { useMapGL } from '../context/MapGLContext';
import { getHost } from '../host/host';

// efbX gives no guaranteed update rate for simData; this is its SDK sample's interval
const POLL_MS = 5000;

// The user's own aircraft in the simulator. Never moves the camera: that belongs to the page.
const MapOwnAircraft = () => {
    const map = useMapGL();

    useEffect(() => {
        const element = document.createElement('div');
        element.className = 'own-aircraft';
        element.setAttribute('role', 'img');
        element.setAttribute('aria-label', 'Your aircraft');
        element.innerHTML = '<i class="fa-sharp fa-plane-up" aria-hidden="true"></i>';

        const marker = new maplibregl.Marker({ element, anchor: 'center', rotationAlignment: 'map' });

        const update = () => {
            const position = getHost().getPosition();

            if (position) {
                marker.setLngLat([position.lon, position.lat]).setRotation(position.heading ?? 0).addTo(map);
            } else {
                marker.remove();
            }
        };

        update();
        const timer = setInterval(update, POLL_MS);

        return () => {
            clearInterval(timer);
            marker.remove();
        };
    }, [map]);

    return null;
};

export default MapOwnAircraft;
