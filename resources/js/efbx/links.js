// The website's plain links to its own pages (Logout) load a page; in efbX that address is efbX's.
// Runs after React's handlers, so a link that already does something itself is left alone.
export const pathToVisit = (event, pathOf) => {
    const link = event.target.closest?.('a[href]');

    if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
        return null;
    }

    if ((link.target && link.target !== '_self') || link.hasAttribute('download') || link.getAttribute('href').startsWith('#')) {
        return null;
    }

    return pathOf(link.href);
};
