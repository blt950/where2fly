import { getHost } from '../components/host/host';

// Delegated, so links rendered later by React are tracked as well. Only the domain is sent, never the full URL.
export const trackExternalLinks = () => {
    document.addEventListener('click', (event) => {
        const link = event.target.closest?.('a[href^="http"]');

        if (link && !getHost().isOurs(link.href)) {
            window.umami?.track('External Link Click', { url: link.hostname });
        }
    });
};
