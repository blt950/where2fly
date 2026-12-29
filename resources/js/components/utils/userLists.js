// Lists come from localStorage and the API, and a stale or malformed entry would take the whole
// map down, so a nullish check isn't enough
export const asList = (value) => (Array.isArray(value) ? value : []);

// One source for every visible list — the airports already carry their list's color, so
// merging keeps a single set of layers instead of one per list.
export const mergeListAirports = (lists) => Object.assign(
    {},
    ...asList(lists)
        .filter((list) => list && !list.hidden)
        .map((list) => list.airports)
        .filter((airports) => airports && typeof airports === 'object'),
);
