import { getHost } from '../components/host/host';

// `url` for a link, `button` for one that opens an efbX app
export const trackExternalLink = (data) => window.umami?.track('External Link Click', data);

// Delegated, so links rendered later by React are tracked as well. Only the domain is sent, never the full URL.
export const trackExternalLinks = () => {
    document.addEventListener('click', (event) => {
        const link = event.target.closest?.('a[href^="http"]');

        if (link && !getHost().isOurs(link.href)) {
            trackExternalLink({ url: link.hostname });
        }
    });
};
