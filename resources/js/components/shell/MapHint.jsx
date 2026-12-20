import { useState } from 'react';
import { Link, usePage } from '@inertiajs/react';

import { readStored, writeStored } from '../utils/storage';

const DISMISSED_KEY = 'dismissedHints';

// The hint over the map from MapHintHelper (`mapHint`). Dismissing one is for good on this device,
// and leaves the others.
const MapHint = () => {
    const hint = usePage().props.mapHint;
    const [dismissed, setDismissed] = useState(() => readStored(DISMISSED_KEY, []));

    if (!hint || dismissed.includes(hint.key)) {
        return null;
    }

    const dismiss = () => {
        const next = [...dismissed, hint.key];
        setDismissed(next);
        writeStored(DISMISSED_KEY, next);
    };

    return (
        <div className="hint">
            <i className={`fa-sharp ${hint.icon}`} aria-hidden="true"></i>
            <span>{hint.text} <Link href={hint.link.href}>{hint.link.label}</Link></span>
            <button type="button" className="btn-close" aria-label="Dismiss hint" onClick={dismiss}></button>
        </div>
    );
};

export default MapHint;
