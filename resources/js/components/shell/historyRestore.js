// Shared props restored from history are as old as their entry. Its flash messages have been
// read; and if the login has changed since, the navigation, lists and map hint are asked for again.
const SESSION_PROPS = ['nav', 'alerts', 'mapHint', 'csrfToken', 'listsRevision'];
const accountIn = (page) => page.props.nav?.account?.label ?? null;

// umami only follows pushState/replaceState, so after Back it would put events on the page just left
// and miss a return to it. This tells it the URL; w2fPageRestored keeps that from being a page view.
const syncAnalyticsUrl = () => {
    window.w2fPageRestored?.(window.location.href);
    window.history.replaceState(window.history.state, '', window.location.href);
};

export const watchHistoryRestores = (router) => {
    let account;
    let loaded = false;

    router.on('navigate', (event) => {
        const { page, type } = event.detail;
        // Arriving by Back from another site is a full load, yet Inertia calls it 'history' too
        const restored = loaded && type === 'history';

        loaded = true;

        if (type !== 'history') {
            account = accountIn(page);
            return;
        }

        if (restored) {
            syncAnalyticsUrl();
        }

        if (account !== undefined && accountIn(page) !== account) {
            router.reload({ only: SESSION_PROPS });
        } else if (page.props.alerts?.messages?.length) {
            router.replace({
                props: (props) => ({ ...props, alerts: { ...props.alerts, messages: [] } }),
                preserveState: true,
                preserveScroll: true,
            });
        }
    });

    // Back onto a page the browser kept whole (bfcache), e.g. after logging out: same staleness
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            router.reload({ only: SESSION_PROPS });
        }
    });
};
