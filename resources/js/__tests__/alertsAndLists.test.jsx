// @vitest-environment jsdom
import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

let props;

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ children, href, className }) => <a href={href} className={className}>{children}</a>,
    usePage: () => ({ props }),
}));

const { default: Alerts } = await import('../components/shell/Alerts');
const { default: Lists } = await import('../pages/Lists');

beforeEach(() => vi.stubGlobal('route', (name, id) => (id === undefined ? name : `${name}/${id}`)));

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

describe('Alerts', () => {
    const NOTICE = { key: 'missing-airport', variant: 'warning', text: 'ZZZZ could not be found.' };

    it('shows the flash messages, then the shell\'s own notices, as plain text', () => {
        props = { alerts: { messages: [{ key: 'error', variant: 'danger', text: '<b>No</b> airport' }], verification: null } };
        render(<Alerts notices={[NOTICE]} />);

        const alerts = screen.getAllByRole('alert');
        expect(alerts.map((alert) => alert.textContent.trim())).toEqual(['<b>No</b> airport', NOTICE.text]);
        expect(alerts.map((alert) => alert.className)).toEqual(['alert alert-danger', 'alert alert-warning']);
    });

    it('offers to send the verification email again, with the current token', () => {
        props = { csrfToken: 'token', alerts: { messages: [], verification: { email: 'pilot@example.com', action: '/account/verify/resend' } } };
        render(<Alerts />);

        const { form } = screen.getByRole('button', { name: 'Resend verification email to pilot@example.com' });
        expect([form.method, form.getAttribute('action'), form.elements._token.value]).toEqual(['post', '/account/verify/resend', 'token']);
    });

    it('is empty when there is nothing to say', () => {
        props = { alerts: { messages: [], verification: null } };

        expect(render(<Alerts />).container.innerHTML).toBe('');
    });
});

describe('Lists', () => {
    const list = { id: 7, name: 'Favourites', color: '#ff0000', simulator: 'MSFS 2024', airportsCount: 3, hidden: false };

    it('shows each list with links to hide and edit it', () => {
        render(<Lists lists={[list]} />);

        expect(screen.getByText('Favourites')).toBeTruthy();
        expect(screen.getByText(/3 airports/).textContent).not.toContain('Hidden');
        expect(screen.getByRole('link', { name: 'Hide' }).getAttribute('href')).toBe('list.toggle/7');
        expect(screen.getByRole('link', { name: 'Edit' }).getAttribute('href')).toBe('list.edit/7');
    });

    it('says when a list is hidden, and offers to show it', () => {
        render(<Lists lists={[{ ...list, hidden: true }]} />);

        expect(screen.getByText(/3 airports \(Hidden\)/)).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Show' })).toBeTruthy();
    });

    it('leads to a new list, also without any', () => {
        render(<Lists lists={[]} />);

        expect(screen.getByRole('link', { name: 'Create a new list' }).getAttribute('href')).toBe('list.create');
    });
});
