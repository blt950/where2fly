import { Head, Link, router } from '@inertiajs/react';

import PageTitle from '../components/ui/PageTitle';

const deleteAccount = () => {
    if (window.confirm('Are you sure you want to delete your account?')) {
        router.post(route('user.delete'));
    }
};

const disconnect = (device) => {
    if (window.confirm(`Disconnect ${device.name}?`)) {
        router.post(route('connect.disconnect', device.id));
    }
};

const Account = ({ recoveryUrl, devices }) => (
    <>
        <Head title="Account" />
        <PageTitle title="Account Settings" />

        <div className="container">
            <h2>Reset password</h2>
            <p>You may reset you password by performing an account reset. Your data will <b>not</b> be lost.</p>
            <Link href={recoveryUrl} className="btn btn-primary">Reset password</Link>

            <h2 className="mt-4">efbX</h2>
            {devices.length === 0 && <p>Use Where2Fly inside efbX with this account: choose Login in the app, and enter the code it shows.</p>}
            {devices.map((device) => (
                <div key={device.id} className="d-flex justify-content-between align-items-center mb-2">
                    <div>
                        <strong>{device.name}</strong>{device.current && ' (this device)'}
                        <div className="small text-white-50">Connected {device.connectedAt}{device.lastUsedAt && `, last used ${device.lastUsedAt}`}</div>
                    </div>
                    <button type="button" className="btn btn-outline-light btn-sm" onClick={() => disconnect(device)}>Disconnect</button>
                </div>
            ))}
            <Link href={route('connect')} className="btn btn-primary">Enter a code</Link>

            <h2 className="mt-4">Delete account</h2>
            <p>Deleting your account will remove all your data from the system. This action is irreversible.</p>
            <button type="button" className="btn btn-danger" onClick={deleteAccount}>Delete account</button>
        </div>
    </>
);

// Settings have nothing to show on the map; leave it as it was
Account.keepsMap = true;
Account.drawer = 'full';

export default Account;
