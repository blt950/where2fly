import { useState } from 'react';

import FieldError from './FieldError';
import { stepDeparture } from './departureStep';

// A UTC time to depart at, typed or stepped a quarter hour at a time. Empty means now.
const DepartureTime = ({ start, error }) => {

    // Old input keeps whatever shape a mangled bookmark had
    const [time, setTime] = useState(typeof start === 'string' ? start : '');
    const [announced, setAnnounced] = useState('');
    const isNow = time === '';

    const step = (direction) => {
        const next = stepDeparture(time, direction);

        setTime(next);
        // The focus stays on the button, so a screen reader wouldn't hear the field change
        setAnnounced(next === '' ? 'Departing now' : `Departing ${next} UTC`);
    };

    return (
        <>
            <label htmlFor="departureTime">Departing (UTC)</label>
            <div className="input-group departure-time">
                {/* aria-disabled, not disabled: that would drop the focus on reaching now */}
                <button type="button" className="btn" aria-label="15 minutes earlier" aria-disabled={isNow} onClick={() => !isNow && step(-1)}>
                    <i className="fa-sharp fa-minus" aria-hidden="true"></i>
                </button>
                {/* Unnamed while empty, which keeps it out of the search's URL */}
                <input type="text" className="form-control" id="departureTime" name={isNow ? undefined : 'departureTime'}
                    inputMode="numeric" autoComplete="off" maxLength="5" placeholder="now"
                    pattern="([01]?[0-9]|2[0-3]):?[0-5][0-9]" title="UTC time, such as 1830"
                    aria-invalid={error ? true : undefined} aria-describedby={error ? 'departureTime-error' : undefined}
                    value={time} onChange={(event) => setTime(event.target.value.trim())} />
                <button type="button" className="btn" aria-label="15 minutes later" onClick={() => step(1)}>
                    <i className="fa-sharp fa-plus" aria-hidden="true"></i>
                </button>
            </div>
            <span className="visually-hidden" role="status">{announced}</span>
            <div id="departureTime-error"><FieldError message={error} /></div>
        </>
    );
};

export default DepartureTime;
