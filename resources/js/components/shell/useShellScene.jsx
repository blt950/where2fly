import { useMemo, useRef } from 'react';

import { SCENE_DEFAULTS } from '../map/mapScene';

// A page's static `mapScene(props)`, read during render so the first visit constructs the map with
// the right camera. A page with `keepsMap` leaves the map as the previous page had it.
export const useShellScene = (Page, props) => {
    const lastScene = useRef(SCENE_DEFAULTS);
    const scene = useMemo(
        () => (Page?.keepsMap ? lastScene.current : Page?.mapScene?.(props) ?? SCENE_DEFAULTS),
        [Page, props],
    );
    lastScene.current = scene;

    return scene;
};
