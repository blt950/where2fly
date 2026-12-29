const STEP = 15;
const DAY = 24 * 60;
// The server reads a time up to an hour ago as now (CalculationHelper::departureAt)
const GRACE = 60;

const parse = (time) => {
    const [, hours, minutes] = time.trim().match(/^([01]?\d|2[0-3]):?([0-5]\d)$/) ?? [];

    return hours === undefined ? null : Number(hours) * 60 + Number(minutes);
};

const format = (minutes) => [Math.floor(minutes / 60) % 24, minutes % 60].map((part) => String(part).padStart(2, '0')).join(':');

const utcMinutes = (date) => date.getUTCHours() * 60 + date.getUTCMinutes();

// Minutes until the next time a UTC clock shows `time`; 0 for now, just missed or unreadable
export const minutesAhead = (time, date = new Date()) => {
    const now = utcMinutes(date);
    const ahead = ((parse(time) ?? now) - now + DAY) % DAY;

    return ahead >= DAY - GRACE ? 0 : ahead;
};

// The quarter hour after (1) or before (-1) a UTC time of day. '' is now: the earliest there is.
export const stepDeparture = (time, direction, date = new Date()) => {
    const now = utcMinutes(date);
    const current = now + minutesAhead(time, date);

    if (direction < 0) {
        const earlier = (Math.ceil(current / STEP) - 1) * STEP;

        return earlier <= now ? '' : format(earlier);
    }

    const later = (Math.floor(current / STEP) + 1) * STEP;

    // Any later would wrap around to now
    return later - now >= DAY - GRACE ? time : format(later);
};
