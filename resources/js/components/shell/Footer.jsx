import { Fragment, useCallback, useEffect, useRef, useState } from 'react';
import { usePage } from '@inertiajs/react';

import NavItem from './NavItem';
import { useCreditsApart } from './useCreditsApart';
import { useMapLayout } from '../context/MapLayoutContext';

// The links come from NavigationHelper (`nav.info`). On the compact layout, and where they don't fit
// beside the links, the map credits sit behind an ⓘ under the layers button.
const Footer = () => {
    const { info, version } = usePage().props.nav;
    const { compact, wideSlot, registerFooter } = useMapLayout();
    const [open, setOpen] = useState(false);
    const [apart, footerRef] = useCreditsApart(compact);
    const setFooter = useCallback((element) => {
        footerRef.current = element;
        registerFooter(element);
    }, [footerRef, registerFooter]);

    // Opening the layers panel counts as outside too: the two open in the same place
    const toggleRef = useRef(null);
    useEffect(() => {
        if (!open) {
            return undefined;
        }
        const closeOutside = ({ target }) => {
            if (!footerRef.current?.contains(target) && !toggleRef.current?.contains(target)) {
                setOpen(false);
            }
        };
        document.addEventListener('pointerdown', closeOutside);
        return () => document.removeEventListener('pointerdown', closeOutside);
    }, [open, footerRef]);

    // A wide page covers the map, its controls and so the ⓘ: nothing to credit, and no way to close it
    const shown = open && !wideSlot;
    const className = ['mt-auto text-white-50', apart && 'credits-apart', shown && 'open'].filter(Boolean).join(' ');

    return (
        <>
            {(compact || apart) && (
                <button type="button" ref={toggleRef} className="map-controls-toggle attribution-toggle" aria-label="Map credits"
                    aria-expanded={shown} aria-controls={compact ? 'map-credits' : 'map-attribution'} onClick={() => setOpen(!open)}>
                    <i className="fa-sharp fa-circle-info" aria-hidden="true"></i>
                </button>
            )}
            <footer id="map-credits" ref={setFooter} className={className}>
                <div>
                    {version}
                    {info.map((item) => (
                        <Fragment key={item.key}>
                            {' | '}<NavItem item={item} className="text-white-50 text-decoration-underline" />
                        </Fragment>
                    ))}
                </div>
                {/* MapAttribution portals the attribution of the sources being drawn into here. */}
                <div id="map-attribution"></div>
            </footer>
        </>
    );
};

export default Footer;
