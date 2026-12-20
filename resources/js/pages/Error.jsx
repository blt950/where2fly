import { Head, Link } from '@inertiajs/react';

import CrashFeedback from '../components/feedback/CrashFeedback';
import ErrorIcon from '../components/ui/ErrorIcon';

const MESSAGES = {
    403: ['Not allowed', 'You don\'t have access to this page.'],
    404: ['Page not found', 'This page doesn\'t exist, or it has moved.'],
    429: ['Too many requests', 'That went a bit too fast for us. Please wait a minute and try again.'],
    500: ['Something went wrong', 'That one is on us. We\'ve been told about it, so please try again in a little while.'],
    503: ['Down for maintenance', 'Where2Fly is being updated. Please try again in a few minutes.'],
};

// What the server renders for an error (bootstrap/app.php), inside the shell like any other page.
// A 500 also asks what happened, attached to its Sentry event (`sentryEventId`).
const ErrorPage = ({ status, sentryEventId = null }) => {
    const [title, message] = MESSAGES[status] ?? MESSAGES[500];

    return (
        <>
            <Head title={title} />

            <div className="container error-page">
                <ErrorIcon status={status} />

                <h1 className="error-headline">
                    <span className="error-code">{status}</span>
                    <span>{title}</span>
                </h1>
                <p>{message}</p>
                <Link href={route('front')} className="btn btn-primary">
                    <i className="fa-sharp fa-search" aria-hidden="true"></i> Go to search
                </Link>

                {status === 500 && <CrashFeedback eventId={sentryEventId} />}
            </div>
        </>
    );
};

// Nothing to show on the map, so it stays as the previous page left it
ErrorPage.keepsMap = true;
ErrorPage.drawer = 'full';

export default ErrorPage;
