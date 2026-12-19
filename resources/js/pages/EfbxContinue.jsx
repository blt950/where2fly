import { Head, Link } from '@inertiajs/react';

import PageTitle from '../components/ui/PageTitle';
import QrCode from '../components/ui/QrCode';

const TEXT = {
    register: { title: 'Register', intro: 'Create your account on our website:' },
    recovery: { title: 'Reset Account', intro: 'Reset your password on our website. You will have to sign in here again afterwards:' },
};

// What the efbX app can't do itself, since its spam check only runs on our own site
const EfbxContinue = ({ action, url }) => {
    const { title, intro } = TEXT[action];

    return (
        <>
            <Head title={title} />
            <PageTitle title={title} subtitle="Continue on your phone or computer" />

            <div className="container">
                <p>{intro}</p>
                <QrCode url={url} label="QR code that opens the page" />
                {/* Not a link: it would replace the whole app */}
                <p className="mt-3"><b>{url.replace(/^https?:\/\//, '')}</b></p>
                <p>When you&apos;re done, <Link href={route('login')}>sign in here</Link>.</p>
            </div>
        </>
    );
};

EfbxContinue.keepsMap = true;
EfbxContinue.drawer = 'full';

export default EfbxContinue;
