import { useEffect, useState } from 'react';

// Announces a client-side visit and moves focus to the panel, as a page load would. Keyed on the
// title, which <Head> sets after the visit, so a filter or a selection says nothing.
export const usePageAnnouncement = () => {
    const [announcement, setAnnouncement] = useState('');

    useEffect(() => {
        let shown = document.title;
        const observer = new MutationObserver(() => {
            if (document.title !== shown) {
                shown = document.title;
                setAnnouncement(shown);
                document.querySelector('.shell-stage > main')?.focus({ preventScroll: true });
            }
        });
        observer.observe(document.head, { subtree: true, childList: true, characterData: true });

        return () => observer.disconnect();
    }, []);

    return announcement;
};
