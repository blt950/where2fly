// @vitest-environment jsdom
import { cleanup, render } from '@testing-library/react';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';

import Combobox from '../components/form/Combobox';
import RangeSlider from '../components/form/RangeSlider';

const ITEMS = [
    { value: 'Anywhere', label: 'Anywhere' },
    { divider: 'Countries' },
    { value: 'NO', label: 'Norway' },
    { value: 'SE', label: 'Sweden' },
];

const combobox = () => document.querySelector('u-combobox');
const input = () => combobox().querySelector('input');
const option = (value) => [...document.querySelectorAll('u-option')].find((item) => item.getAttribute('value') === value || item.value === value);

// The element itself is not defined here: a pick is what it leaves behind, a chip and its event
const pick = (...values) => {
    combobox().querySelectorAll('data').forEach((chip) => chip.remove());
    values.forEach((value) => combobox().prepend(Object.assign(document.createElement('data'), { value })));
    combobox().dispatchEvent(new CustomEvent('comboboxafterselect'));
    vi.runAllTimers();
};

afterEach(() => {
    cleanup();
    vi.useRealTimers();
});

describe('Combobox', () => {
    it('builds the options with their headings and a chip per known selected value', () => {
        render(<Combobox id="destination" name="destinations[]" items={ITEMS} selected={['NO', 'GONE']} placeholder="Anywhere" />);

        expect(document.querySelectorAll('u-option')).toHaveLength(3);
        expect(document.querySelector('.divider').textContent).toBe('Countries');
        expect([...combobox().querySelectorAll('data')].map((chip) => [chip.value, chip.textContent])).toEqual([['NO', 'Norway']]);
        expect(combobox().querySelector('select').name).toBe('destinations[]');
        expect(input().getAttribute('list')).toBe('destination-list');
        expect(input().placeholder).toBe('Choose');
    });

    it('tells what is chosen after a pick, and shows the placeholder again once empty', () => {
        vi.useFakeTimers();
        const onChange = vi.fn();
        render(<Combobox id="destination" name="destinations[]" items={ITEMS} placeholder="Anywhere" onChange={onChange} />);
        expect(input().placeholder).toBe('Anywhere');

        pick('NO');
        expect(onChange).toHaveBeenLastCalledWith(['NO']);
        expect(input().placeholder).toBe('Choose');

        pick();
        expect(onChange).toHaveBeenLastCalledWith([]);
        expect(input().placeholder).toBe('Anywhere');
    });

    it('lets an exclusive value stand alone', () => {
        vi.useFakeTimers();
        render(<Combobox id="destination" name="destinations[]" items={ITEMS} selected={['Anywhere']} exclusive={['Anywhere', 'Domestic']} />);

        expect([option('Anywhere').disabled, option('NO').disabled]).toEqual([false, true]);
        expect(document.querySelector('.divider').hidden).toBe(true);

        pick('NO');
        expect([option('Anywhere').disabled, !!option('NO').disabled, !!option('SE').disabled]).toEqual([true, false, false]);
        expect(document.querySelector('.divider').hidden).toBe(false);
    });

    it('is not submitted while disabled', () => {
        const { rerender } = render(<Combobox id="aircraft" name="aircrafts[]" items={ITEMS} disabled hidden />);
        const states = () => [combobox().classList.contains('d-none'), combobox().querySelector('select').disabled, input().disabled];
        expect(states()).toEqual([true, true, true]);

        rerender(<Combobox id="aircraft" name="aircrafts[]" items={ITEMS} />);
        expect(states()).toEqual([false, false, false]);
    });
});

describe('RangeSlider', () => {
    const slider = () => document.getElementById('slider-airtime').noUiSlider;
    const submitted = () => ['airtimeMin', 'airtimeMax'].map((name) => document.querySelector(`input[name="${name}"]`).value);
    const renderSlider = (start) => render(<RangeSlider id="slider-airtime" names={['airtimeMin', 'airtimeMax']}
        range={[0, 12]} step={1} start={start} describe={([min, max]) => `${min}-${max} hours`} />);

    beforeAll(() => {
        // noUiSlider listens for resizes, which jsdom doesn't know
        globalThis.ResizeObserver ??= class { observe() {} unobserve() {} disconnect() {} };
    });

    it('submits where it starts, zeros included', () => {
        renderSlider([0, 5]);

        expect(submitted()).toEqual(['0', '5']);
        expect(document.getElementById('slider-airtime-text').textContent).toBe('0-5 hours');
    });

    it('submits and describes where the handles are moved, in whole steps', async () => {
        renderSlider([0, 5]);
        slider().set([2.4, 9]);

        await vi.waitFor(() => expect(submitted()).toEqual(['2', '9']));
        expect(document.getElementById('slider-airtime-text').textContent).toBe('2-9 hours');
    });
});
