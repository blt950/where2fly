import { Head, Link, router } from '@inertiajs/react';

import { getHost } from '../components/host/host';
import PageTitle from '../components/ui/PageTitle';
import QrCode from '../components/ui/QrCode';
import { useDeviceCode } from '../components/utils/useDeviceCode';

// Login inside the efbX app: a code to approve on the website, from any device. `next` is the page
// that asked for a login.
const EfbxConnect = ({ next }) => {
    const { codes, status, renew } = useDeviceCode(async (token) => {
        await getHost().signIn(token);
        router.visit(next, { replace: true });
    });

    return (
        <>
            <Head title="Login" />
            <PageTitle title="Login" subtitle="Use your phone or computer to sign in" />

            <div className="container">
                {status === 'loading' && <p role="status"><span className="spinner-border spinner-border-sm" aria-hidden="true"></span> Getting a code…</p>}

                {status === 'waiting' && (
                    <>
                        <p>Scan this with your phone, or open <b>{codes.verification_uri.replace(/^https?:\/\//, '')}</b> in a browser and enter the code:</p>
                        <QrCode url={codes.verification_uri_complete} label="QR code that opens the connect page" />
                        <p className="connect-code">{codes.user_code}</p>
                        <p role="status"><span className="spinner-border spinner-border-sm" aria-hidden="true"></span> Waiting for you to confirm…</p>
                    </>
                )}

                {(status === 'expired' || status === 'error') && (
                    <div role="alert">
                        <p>{status === 'expired' ? 'The code has expired.' : 'Could not get a code. Check your connection.'}</p>
                        <button type="button" className="btn btn-primary" onClick={renew}>
                            {status === 'expired' ? 'Get a new code' : 'Try again'}
                        </button>
                    </div>
                )}

                <p className="mt-4"><Link href={route('register')}>Don&apos;t have an account? Register here</Link></p>
            </div>
        </>
    );
};

EfbxConnect.keepsMap = true;
EfbxConnect.drawer = 'full';

export default EfbxConnect;
