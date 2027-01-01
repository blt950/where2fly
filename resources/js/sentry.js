import { init, setUser } from '@sentry/react'

import { getHost } from './components/host/host'

const meta = (name) => document.querySelector(`meta[name="${name}"]`)?.content
const dsn = meta('sentry-dsn')

const EXTENSION = /^(chrome|moz|safari-web|safari)-extension:/i
const SCRIPT_FILE = /\.[mc]?[jt]sx?([?#]|$)/i

// Errors of browser-injected scripts and userscripts, told by their stack: the messages alone
// ("Maximum call stack size exceeded") could just as well be ours.
const isInjected = (event) => {
    const { type, value = '', stacktrace } = event.exception?.values?.at(-1) ?? {}
    const files = (stacktrace?.frames ?? []).map((frame) => frame.filename).filter(Boolean)

    // denyUrls misses these when the last frame is an eval, which has no filename
    if (EXTENSION.test(files.at(-1))) {
        return true
    }

    return files.length > 0
        && !files.some((file) => SCRIPT_FILE.test(file))
        && ((type === 'RangeError' && value.startsWith('Maximum call stack size exceeded'))
            || (type === 'SyntaxError' && value.includes("'appendChild' on 'Node'")))
}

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
            /^HttpNetworkError: Network error/,
            'Script error.',
            /\[Cloudflare Turnstile\] Error: \d{5,6}/,
            /^Importing a module script failed/,
            /error loading dynamically imported module/,
            /Failed to fetch dynamically imported module/,
            "Unexpected token '{'",
            /Java object is gone/,
            /Object Not Found Matching Id:\d+/,
            /^Error: Na$/,
        ],

        beforeSend: (event) => (isInjected(event) ? null : event),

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
