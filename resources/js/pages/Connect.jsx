import { useState } from 'react';
import { Head, Link, router, useForm } from '@inertiajs/react';

import FieldError from '../components/form/FieldError';
import PageTitle from '../components/ui/PageTitle';

// The website's half of signing in to the efbX app: enter the code it shows, then confirm. The QR
// code only fills the code in, so a link someone was sent never connects by itself.
const Connect = ({ request, typed, invalid }) => {
    const [code, setCode] = useState(typed);
    const form = useForm({ code: request?.code ?? '' });

    const look = (event) => {
        event.preventDefault();
        router.get(route('connect'), { code });
    };

    const approve = (event) => {
        event.preventDefault();
        form.post(route('connect.approve'));
    };

    return (
        <>
            <Head title="Connect efbX" />
            <PageTitle title="Connect efbX" subtitle="Sign in to Where2Fly inside efbX" />

            <div className="container">
                {request ? (
                    <form onSubmit={approve}>
                        <p>Does your efbX show this code?</p>
                        <p className="connect-code">{request.code}</p>
                        <p>
                            <b>{request.device}</b> will get full access to your Where2Fly account. Only continue if you
                            started this yourself. You can disconnect it from your account settings at any time.
                        </p>
                        <button type="submit" className="btn btn-primary" disabled={form.processing}>Yes, connect</button>{' '}
                        <Link href={route('front')} className="btn btn-outline-light">Cancel</Link>
                        <FieldError message={form.errors.code} />
                    </form>
                ) : (
                    <form onSubmit={look}>
                        <label htmlFor="code">Code shown in efbX</label>
                        <input type="text" className="form-control text-uppercase" id="code" name="code" placeholder="XXXX-XXXX"
                            autoComplete="off" autoCapitalize="characters" spellCheck="false" maxLength="16" required
                            value={code} onChange={(event) => setCode(event.target.value)} />
                        {invalid && <FieldError message="That code has expired or was already used. Check it, or get a new one in the efbX app." />}
                        <button type="submit" className="btn btn-primary mt-3">Continue</button>
                    </form>
                )}
            </div>
        </>
    );
};

Connect.keepsMap = true;
Connect.drawer = 'full';

export default Connect;
