// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { beforeEach, describe, expect, it } from 'vitest';

// The website inlines this file as a classic script, so the test runs it as one
const script = readFileSync('resources/js/tracking/beforeSend.js', 'utf8');

const view = (url, referrer = '') => window.w2fBeforeSend('event', { url, referrer, title: 't' });
const event = (name, url) => window.w2fBeforeSend('event', { name, url, referrer: '' });

beforeEach(() => {
    delete window.w2fBeforeSend;
    new Function(script)();
});

describe('w2fBeforeSend', () => {
    it('masks the ids of a list or scenery being edited, in the URL and the referrer', () => {
        expect(view('https://w2f.test/lists/42/edit', 'https://w2f.test/scenery/7/edit'))
            .toMatchObject({ url: 'https://w2f.test/lists/x/edit', referrer: 'https://w2f.test/scenery/x/edit' });
    });

    it('masks a password reset token and the email in its query', () => {
        expect(view('/account/recovery/reset/abc123?email=pilot%40example.com').url).toBe('/account/recovery/reset/x');
    });

    it('masks an efbX sign-in code, in the URL and the referrer', () => {
        expect(view('https://w2f.test/connect?code=BCDF-GHJK').url).toBe('https://w2f.test/connect');
        expect(view('/account', 'https://w2f.test/connect?code=BCDF-GHJK').referrer).toBe('https://w2f.test/connect');
    });

    it('masks an email verification link, but not the page that asks for one', () => {
        expect(view('https://w2f.test/account/verify/5/abc123?expires=1&signature=def').url).toBe('https://w2f.test/account/verify/x');
        expect(view('/top', 'https://w2f.test/account/verify/5/abc123?signature=def').referrer).toBe('https://w2f.test/account/verify/x');
        expect(view('/account/verify').url).toBe('/account/verify');
    });

    it('drops performance rows that measured nothing', () => {
        const performance = (vitals) => window.w2fBeforeSend('performance', { url: '/top', referrer: '', duration: 5, ...vitals });

        expect(performance({})).toBe(false);
        expect(performance({ inp: 40 })).toMatchObject({ inp: 40 });
        expect(performance({ cls: 0 })).toMatchObject({ cls: 0 });
        expect(performance({ fcp: 90, lcp: 120, cls: 0.01 })).toMatchObject({ fcp: 90, lcp: 120, cls: 0.01 });
        // Before the first paint
        expect(performance({ ttfb: 50, cls: 0 })).toEqual({ url: '/top', referrer: '', duration: 5, ttfb: 50 });
        expect(performance({ ttfb: 50, fcp: 90, cls: 0 })).toMatchObject({ ttfb: 50, cls: 0 });
    });

    it('strips the selected airport, wherever it sits in the query', () => {
        expect(view('/search?icao=EGLL&airport=ENGM').url).toBe('/search?icao=EGLL');
        expect(view('/top?airport=ENGM').url).toBe('/top');
        expect(view('/search?airport=ENGM&icao=ESSA').url).toBe('/search?icao=ESSA');
    });

    it('counts opening, switching and closing a card as no page view', () => {
        expect(view('/search?icao=EGLL')).toBeTruthy();
        expect(view('/search?icao=EGLL&airport=ENGM')).toBe(false);
        expect(view('/search?icao=EGLL&airport=ESSA')).toBe(false);
        expect(view('/search?icao=EGLL')).toBe(false);
        expect(view('/top')).toBeTruthy();
    });

    it('counts no page view for a restored page, but does for the next one', () => {
        expect(view('https://w2f.test/top')).toBeTruthy();

        window.w2fPageRestored('https://w2f.test/?airport=ENGM');
        expect(view('https://w2f.test/')).toBe(false);
        expect(view('https://w2f.test/top')).toBeTruthy();
    });

    it('lets every named event through, with the same masking', () => {
        view('/search?icao=EGLL');

        expect(event('Interactions', '/search?icao=EGLL&airport=ENGM')).toMatchObject({ name: 'Interactions', url: '/search?icao=EGLL' });
        expect(event('Interactions', '/search?icao=EGLL&airport=ENGM')).toBeTruthy();
    });

    it('passes an empty payload on untouched', () => {
        expect(window.w2fBeforeSend('event', undefined)).toBeUndefined();
    });
});
