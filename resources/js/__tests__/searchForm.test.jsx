// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import DepartureTime from '../components/form/DepartureTime';
import { stepDeparture } from '../components/form/departureStep';
import { formToOld, formUrl } from '../components/form/formQuery';

const sliderStarts = {};

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ children, ...props }) => <a {...props}>{children}</a>,
    router: { visit: vi.fn(), replace: vi.fn() },
    usePage: () => ({ props: { errors: {} } }),
}));
// Both own their DOM; what matters here is what the page hands them
vi.mock('../components/form/Combobox', () => ({ default: () => null }));
vi.mock('../components/form/RangeSlider', () => ({
    default: ({ id, start }) => { sliderStarts[id] = start; return null; },
}));

const { default: SearchForm } = await import('../pages/SearchForm');

const formProps = (old = {}) => ({
    anchor: 'departure', area: 'destination', suggestionSide: 'arrival', prefilledIcao: null, old,
    airlines: [], aircrafts: [], destinationInputs: {}, lists: [],
    aircraftTypes: { JM: { name: 'Narrow Body', description: 'B737' } },
    scoreTypes: { METAR_WINDY: { icon: 'fa-windsock', desc: 'Windy' }, VATSIM_ATC: { icon: 'fa-tower', desc: 'ATC' } },
    searchVersion: 2,
});

const checked = (id) => document.getElementById(id).checked;

beforeEach(() => {
    const router = Object.assign(() => 'search', { current: () => false });
    vi.stubGlobal('route', (name) => (name ? name : router));
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

describe('SearchForm old input', () => {
    it('renders when array fields come back as scalars from a mangled bookmark', () => {
        const old = { arrivalWhitelists: '5', destinations: 'EU', departureWhitelists: '1', aircrafts: 'B738', scores: 'x', destinationAirportSize: 'large_airport' };

        expect(() => render(<SearchForm {...formProps(old)} />)).not.toThrow();
        expect(checked('destinationAirportSizeLarge')).toBe(true);
    });
});

describe('formQuery', () => {
    const form = (html) => {
        document.body.innerHTML = `<form action="http://w2f.test/search">${html}</form>`;
        return document.querySelector('form');
    };

    it('builds the query a native GET submit would, brackets and order kept', () => {
        const query = formUrl(form(`
            <input name="icao" value="ENGM">
            <select name="destinations[]" multiple><option value="C-EU" selected></option><option value="NO" selected></option></select>
            <input type="radio" name="scores[METAR_WINDY]" value="1" checked>
            <input type="checkbox" name="sortByATC" value="1">
        `));

        expect(decodeURIComponent(query)).toBe('http://w2f.test/search?icao=ENGM&destinations[]=C-EU&destinations[]=NO&scores[METAR_WINDY]=1');
    });

    it('shapes the fields like Laravel old input, recording named unchecked boxes as 0', () => {
        const old = formToOld(form(`
            <input name="icao" value="ENGM">
            <select name="destinations[]" multiple><option value="C-EU" selected></option></select>
            <input type="radio" name="scores[METAR_WINDY]" value="1" checked>
            <input type="checkbox" name="sortByWeather" value="1" checked>
            <input type="checkbox" name="sortByATC" value="1">
        `), ['sortByWeather', 'sortByATC']);

        expect(old).toEqual({ icao: 'ENGM', destinations: ['C-EU'], scores: { METAR_WINDY: '1' }, sortByWeather: '1', sortByATC: '0' });
    });
});

describe('SearchForm labels', () => {
    it.each([
        ['departure', 'destination', 'arrival', ['Destination parameters', 'Arrival Temperature', 'Arrival Elevation', 'Arrival Runway Length']],
        ['arrival', 'origin', 'departure', ['Origin parameters', 'Departure Temperature', 'Departure Elevation', 'Departure Runway Length']],
    ])('names the airports a filter applies to: the suggested ones, not the %s', (anchor, area, suggestionSide, labels) => {
        render(<SearchForm {...formProps()} {...{ anchor, area, suggestionSide }} />);

        labels.forEach((label) => expect(screen.getByText(label)).toBeTruthy());
    });
});

describe('SearchForm defaults', () => {
    it('starts from the documented defaults without old input', () => {
        render(<SearchForm {...formProps()} />);

        expect(checked('metcondition_all')).toBe(true);
        expect(checked('METAR_WINDY_neutral')).toBe(true);
        expect(checked('destinationAirbases_exclude')).toBe(true);
        expect(checked('flightDirection_neutral')).toBe(true);
        expect(checked('sortByWeather') && checked('sortByATC')).toBe(true);
        expect(checked('destinationWithRoutesOnly')).toBe(false);
        expect(checked('destinationAirportSizeSmall') && checked('destinationAirportSizeLarge')).toBe(true);
        expect(sliderStarts['slider-temperature']).toEqual([-60, 60]);
        expect(sliderStarts['slider-airtime']).toEqual([0, 5]);
    });

    it('fills every field back in from old input, zeros included', () => {
        render(<SearchForm {...formProps({
            metcondition: 'IFR', scores: { METAR_WINDY: '1' }, destinationAirbases: '0', flightDirection: 'NE',
            sortByWeather: '0', sortByATC: '1', destinationWithRoutesOnly: '1', destinationAirportSize: ['large_airport'],
            temperatureMin: '0', temperatureMax: '20', elevationMin: '0', elevationMax: '4000',
        })} />);

        expect(checked('metcondition_ifr')).toBe(true);
        expect(checked('METAR_WINDY_include')).toBe(true);
        // With old scores present, a reason missing from them is left unset
        expect(['exclude', 'neutral', 'include'].some((state) => checked(`VATSIM_ATC_${state}`))).toBe(false);
        expect(checked('destinationAirbases_neutral')).toBe(true);
        expect(checked('flightDirection_northeast')).toBe(true);
        expect(checked('sortByWeather')).toBe(false);
        expect(checked('destinationWithRoutesOnly')).toBe(true);
        expect(checked('sortByATC')).toBe(true);
        expect(checked('destinationAirportSizeSmall')).toBe(false);
        expect(checked('destinationAirportSizeLarge')).toBe(true);
        expect(sliderStarts['slider-temperature']).toEqual([0, 20]);
        expect(sliderStarts['slider-elevation']).toEqual([0, 4000]);
    });

    it('prefers a prefilled ICAO and then locks the anchor whitelist', () => {
        render(<SearchForm {...formProps({ icao: 'EGLL' })} prefilledIcao="ENGM" />);

        expect(document.getElementById('icao').value).toBe('ENGM');
        expect(document.getElementById('anchorWhitelistLocked')).not.toBeNull();
    });
});

describe('Departure time', () => {
    const field = () => document.getElementById('departureTime');

    it('stays out of the query while it is now, and steps there and back', () => {
        render(<SearchForm {...formProps()} />);
        const earlier = screen.getByRole('button', { name: '15 minutes earlier' });
        const inQuery = () => new FormData(document.getElementById('form')).has('departureTime');

        expect(earlier.getAttribute('aria-disabled')).toBe('true');
        expect(inQuery()).toBe(false);

        fireEvent.click(screen.getByRole('button', { name: '15 minutes later' }));
        expect(field().value).toMatch(/^\d\d:(00|15|30|45)$/);
        expect(inQuery()).toBe(true);
        expect(screen.getByRole('status').textContent).toBe(`Departing ${field().value} UTC`);

        fireEvent.click(earlier);
        expect(field().value).toBe('');
        expect(screen.getByRole('status').textContent).toBe('Departing now');
    });

    it.each([
        ['now to the next quarter', '14:05', '', 1, '14:15'],
        ['a whole quarter on', '14:05', '14:15', 1, '14:30'],
        ['a typed time to the quarter after', '14:05', '1837', 1, '18:45'],
        ['a typed time to the quarter before', '14:05', '1837', -1, '18:30'],
        ['back to now', '14:05', '14:15', -1, ''],
        ['past midnight', '23:50', '', 1, '00:00'],
        ['back over midnight', '23:20', '00:00', -1, '23:45'],
        ['tomorrow stays tomorrow', '14:05', '12:00', -1, '11:45'],
        ['a time just missed counts as now', '14:05', '14:00', 1, '14:15'],
        ['not all the way round to now', '14:05', '13:00', 1, '13:00'],
        ['a typo starts from now', '14:05', 'abc', 1, '14:15'],
    ])('steps %s', (_, now, time, direction, expected) => {
        expect(stepDeparture(time, direction, new Date(`2026-12-29T${now}:30Z`))).toBe(expected);
    });

    it('accepts the ways to write a UTC time, and nothing else', () => {
        render(<SearchForm {...formProps({ departureTime: '1830' })} />);
        const valid = (value) => { fireEvent.change(field(), { target: { value } }); return field().checkValidity(); };

        expect(field().value).toBe('1830');
        expect(['1830', '18:30', '915', '0000'].every(valid)).toBe(true);
        expect(['2530', '1860', '18', 'soon'].some(valid)).toBe(false);
    });

    it('names the field and ties a rejected time to its error', () => {
        const { rerender } = render(<DepartureTime start="2530" error="Enter the departure time in UTC, such as 1830." />);
        const input = screen.getByLabelText('Departing (UTC)');

        expect(input.getAttribute('aria-invalid')).toBe('true');
        expect(document.getElementById(input.getAttribute('aria-describedby')).textContent).toContain('such as 1830');

        rerender(<DepartureTime start="2530" />);
        expect(input.hasAttribute('aria-invalid')).toBe(false);
    });

    it('ignores a mangled value', () => {
        render(<SearchForm {...formProps({ departureTime: ['1830'] })} />);

        expect(field().value).toBe('');
    });
});
