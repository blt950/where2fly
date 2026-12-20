import { useCallback, useRef, useState } from 'react';

// A page's resting stop on the compact layout: `Page.drawer = 'full'` for pages to read or fill
// in (text pages, account, lists, feedback); 'keep' for results, which stay as the search left them
// (a collapsed drawer comes back to half); half otherwise.
export const preferredStop = (Page) => Page?.drawer ?? 'half';
// The search forms are one page to the user: switching between their tabs leaves the drawer alone
const sameForm = (Page, previous) => Boolean(Page?.drawerGroup) && Page.drawerGroup === previous?.drawerGroup;
const settleTo = (preferred, current) => (preferred !== 'keep' ? preferred : current === 'peek' ? 'half' : current);

// Where the compact layout's drawer rests (drawerStops.js), as the page and the selection ask.
// Both are settled during render, so the drawer reports its new height before the map moves.
// `mode` from useLayoutMode: only a sheet ('sheet') has stops to move between; the side-docked
// drawer keeps its stop for when the phone turns upright again.
export const useDrawerStop = ({ mode, Page, sceneVersion, selectedCard }) => {
    const compact = mode !== 'panel';
    const preferred = preferredStop(Page);
    const currentMode = useRef(mode);
    currentMode.current = mode;
    const [stop, setStop] = useState(compact ? settleTo(preferred, 'half') : 'half');

    // A new page, or new content on the same page (results after a search from a raised form,
    // another filter), starts at the page's own stop; so does a new layout (turning the phone)
    const [settledPage, setSettledPage] = useState({ Page, sceneVersion, mode });
    const [settledFor, setSettledFor] = useState(null);
    const [stopBefore, setStopBefore] = useState(null);
    const newPage = Page !== settledPage.Page || sceneVersion !== settledPage.sceneVersion;

    if (newPage || mode !== settledPage.mode) {
        setSettledPage({ Page, sceneVersion, mode });
        if (newPage) {
            setStopBefore(null);
        }
        if (compact) {
            const keep = newPage && sameForm(Page, settledPage.Page);
            setStop((current) => settleTo(keep ? 'keep' : preferred, current));
        }
    } else if (selectedCard !== settledFor) {
        // An airport settles the drawer at half, so the map shows it too; closing its card puts the
        // drawer back. Only once a new page has settled, so it's never the old page's stop.
        setSettledFor(selectedCard);
        if (!selectedCard) {
            setStopBefore(null);
        } else if (compact && !settledFor) {
            setStopBefore(stop);
        }
        if (compact) {
            setStop(selectedCard ? 'half' : stopBefore ?? stop);
        }
    }

    // Moves the drawer for the page. An open airport card can still be about to put it back, so that
    // stop moves too.
    const moveForPage = useCallback((move) => {
        setStop(move);
        setStopBefore((before) => before && move(before));
    }, []);

    // A collapsed drawer comes back for the page: the bottom nav, or a new alert
    const raiseDrawer = useCallback(() => moveForPage((current) => (current === 'peek' ? settleTo(preferred, current) : current)),
        [moveForPage, preferred]);

    // For after a visit, once the page has settled the drawer at its own stop
    const openDrawerFully = useCallback(() => moveForPage(() => 'full'), [moveForPage]);

    // A collapsed drawer comes back for the airport card already open, which rests at half on every page
    const raiseCard = useCallback(() => setStop((current) => settleTo('keep', current)), []);

    // Tapping the map itself gets a sheet out of the way
    const onBackgroundClick = useCallback(() => {
        if (currentMode.current === 'sheet') {
            setStop('peek');
        }
    }, []);

    return { stop, setStop, raiseDrawer, raiseCard, openDrawerFully, onBackgroundClick };
};
