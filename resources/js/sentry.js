import { init, setUser } from '@sentry/react'

import { getHost } from './components/host/host'

const meta = (name) => document.querySelector(`meta[name="${name}"]`)?.content
const dsn = meta('sentry-dsn')

if (dsn) {
    const client = init({
        dsn,
        release: meta('sentry-release'),
        environment: meta('sentry-environment'),

        tracesSampleRate: 0,
        initialScope: { tags: { client: getHost().name } },

        ignoreErrors: [
            'ResizeObserver loop limit exceeded',
            'ResizeObserver loop completed with undelivered notifications',
            'AbortError',
            'The operation was aborted',
            /^Failed to fetch( \(.+\))?$/,
            /^Load failed( \(.+\))?$/,
            /^NetworkError when attempting to fetch resource\.( \(.+\))?$/,
            'Script error.',
            /\[Cloudflare Turnstile\] Error: \d{5,6}/,
            /^Importing a module script failed/,
            /error loading dynamically imported module/,
            /Failed to fetch dynamically imported module/,
            "Unexpected token '{'",
            /Java object is gone/,
        ],

        denyUrls: [
            /beacon\.min\.js/i,
            /^iabjs:\/\//i,
            /static\.cloudflareinsights\.com/i,
            /extensions\//i,
            /^chrome:\/\//i,
            /^chrome-extension:\/\//i,
            /^moz-extension:\/\//i,
            /^safari-web-extension:\/\//i,
        ],
    })

    // In efbX the page's address can be the user's own network address, and it ends up all over an
    // event (URLs, breadcrumbs, stack frames). Not beforeSend: that one skips feedback.
    if (getHost().hidesOrigin) {
        client?.on('beforeSendEvent', (event) => {
            delete event.request?.headers?.Referer

            // Sentry's own working data: never sent, and it can be circular
            const sent = { ...event, sdkProcessingMetadata: undefined }
            Object.assign(event, JSON.parse(JSON.stringify(sent).replaceAll(window.location.origin, 'efbx://app')))
        })
    }

    const userId = meta('sentry-user-id')

    if (userId) {
        setUser({ id: userId })
    }
}
