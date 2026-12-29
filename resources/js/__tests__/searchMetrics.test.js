// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { trackSearch } from '../components/form/searchMetrics';

const form = (html) => {
    document.body.innerHTML = `<form>${html}</form>`;
    return document.querySelector('form');
};

const FIELDS = `
    <input name="icao" value="">
    <select name="codeletter"><option value="JM" selected></option></select>
    <input type="checkbox" name="sortByWeather" checked>
    <input type="checkbox" name="sortByATC">
    <select name="destinations[]" multiple><option value="C-EU" selected></option><option value="NO" selected></option></select>
    <select name="airlines[]" multiple><option value="SAS"></option></select>
    <select name="departureWhitelists[]" multiple disabled><option value="3" selected></option></select>
    <input type="radio" name="scores[METAR_WINDY]" value="1" checked>
    <input type="radio" name="scores[METAR_WINDY]" value="-1">
    <input type="radio" name="scores[VATSIM_ATC]" value="0">
    <input type="radio" name="metcondition" value="IFR" checked>
    <input name="airtimeMin" value="1"><input name="airtimeMax" value="5">
    <input name="distanceMin" value="0"><input name="distanceMax" value="6000">
`;

beforeEach(() => { window.umami = { track: vi.fn() }; });
afterEach(() => { delete window.umami; vi.useRealTimers(); });

describe('trackSearch', () => {
    it('reports which filters a search used', () => {
        trackSearch(form(FIELDS));

        expect(window.umami.track).toHaveBeenCalledWith('Search', { filter: expect.objectContaining({
            icao: 'Random',
            codeletter: 'JM',
            sortByWeather: true,
            sortByATC: false,
            METAR_WINDY: '1',
            metcondition: 'IFR',
            hours: '1-5',
            distance: '0-6000',
            destinations: ['C-EU', 'NO'],
        }) });
    });

    it('leaves out a score nobody chose and a slider the form does not have', () => {
        trackSearch(form(FIELDS));
        const { filter } = window.umami.track.mock.calls[0][1];

        expect(filter).not.toHaveProperty('VATSIM_ATC');
        expect(filter).not.toHaveProperty('temperature');
    });

    it('names the default for an empty or disabled multiselect', () => {
        trackSearch(form(FIELDS));
        const { filter } = window.umami.track.mock.calls[0][1];

        expect(filter.airlines).toEqual(['Any']);
        // Disabled by a typed ICAO: its selection doesn't count
        expect(filter.departureWhitelists).toEqual(['None']);
        expect(filter.aircrafts).toEqual(['Any']);
    });

    it('reports the routes box both ways', () => {
        const reported = (attributes) => {
            trackSearch(form(`<input type="checkbox" name="destinationWithRoutesOnly" value="1" ${attributes}>`));
            return window.umami.track.mock.lastCall[1].filter.destinationWithRoutesOnly;
        };

        expect([reported(''), reported('checked')]).toEqual(['0', '1']);
    });

    it('reports how many minutes ahead the departure is, in quarters', () => {
        vi.useFakeTimers({ now: new Date('2026-12-29T14:05:30Z') });
        const reported = (time) => {
            trackSearch(form(`<input id="departureTime" value="${time}">`));
            return window.umami.track.mock.lastCall[1].filter.departureTime;
        };

        // One, two and three presses of +
        expect(['14:15', '14:30', '14:45'].map(reported)).toEqual(['+15', '+30', '+45']);
        expect(['1805', '1200'].map(reported)).toEqual(['+240', '+1320']);
        // Untouched, and a time that passed while the form was open: the server searches from now
        expect(['', '14:00'].map(reported)).toEqual(['Now', 'Now']);
    });

    it('reports the typed ICAO, and does nothing without umami', () => {
        trackSearch(form('<input name="icao" value="ENGM">'));
        expect(window.umami.track.mock.calls[0][1].filter.icao).toBe('ENGM');

        delete window.umami;
        expect(() => trackSearch(form(FIELDS))).not.toThrow();
    });
});
