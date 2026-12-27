import { useLayoutEffect, useRef, useState } from 'react';

const APART = 'credits-apart';

// Whether the links and the map credits don't fit one line of the wide layout's footer. Measured, as
// the credits' length follows the layers being drawn. Returns [apart, footerRef].
export const useCreditsApart = (compact) => {
    const footerRef = useRef(null);
    const [apart, setApart] = useState(false);

    useLayoutEffect(() => {
        const footer = footerRef.current;
        if (compact || !footer) {
            setApart(false);
            return undefined;
        }
        const [links, credits] = footer.children;

        // Always measured with the credits in the footer, or the answer would flip back and forth
        const measure = () => {
            const wasApart = footer.classList.contains(APART);
            footer.classList.remove(APART);
            const wraps = credits.offsetHeight > 0 && credits.offsetTop >= links.offsetTop + links.offsetHeight;
            footer.classList.toggle(APART, wasApart);
            setApart(wraps);
        };

        measure();
        const resized = new ResizeObserver(measure);
        resized.observe(footer);
        resized.observe(links);
        // The credits are portalled in by MapAttribution, and have no size to observe while hidden
        const changed = new MutationObserver(measure);
        changed.observe(credits, { childList: true, subtree: true, characterData: true });

        return () => {
            resized.disconnect();
            changed.disconnect();
        };
    }, [compact]);

    return [apart, footerRef];
};
