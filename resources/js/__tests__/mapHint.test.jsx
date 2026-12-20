// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

let mapHint;

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { mapHint } }),
    Link: ({ children, href }) => <a href={href}>{children}</a>,
}));

const { default: MapHint } = await import('../components/shell/MapHint');

const hint = (key) => ({ key, icon: 'fa-lightbulb-on', text: `Hint ${key}.`, link: { label: 'Go', href: `/${key}` } });

beforeEach(() => window.localStorage.clear());
afterEach(cleanup);

describe('MapHint', () => {
    it('links to what it suggests', () => {
        mapHint = hint('register');
        render(<MapHint />);

        expect(screen.getByRole('link', { name: 'Go' }).getAttribute('href')).toBe('/register');
    });

    it('stays away once dismissed, while another hint still shows', () => {
        mapHint = hint('register');
        const { container, unmount } = render(<MapHint />);
        fireEvent.click(screen.getByRole('button', { name: 'Dismiss hint' }));
        expect(container.innerHTML).toBe('');
        unmount();

        const { container: later, rerender } = render(<MapHint />);
        expect(later.innerHTML).toBe('');

        mapHint = hint('first-list');
        rerender(<MapHint />);
        expect(screen.getByText(/Hint first-list/)).toBeTruthy();
    });
});
