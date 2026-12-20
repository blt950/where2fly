// @vitest-environment jsdom
import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';

let nav;

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { nav } }),
    Link: ({ children, href }) => <a href={href}>{children}</a>,
}));

const { default: BottomNav } = await import('../components/shell/BottomNav');

const navWith = (unread) => ({
    main: [], community: [], info: [], account: null, login: null, moreActive: false, version: 'v1',
    feedback: { key: 'feedback', label: 'Feedback', href: '/feedback', shell: true, unread },
});

afterEach(cleanup);

describe('BottomNav', () => {
    it('marks unread feedback with a dot, and says so to screen readers', () => {
        nav = navWith(true);
        const { container, rerender } = render(<BottomNav />);

        expect(container.querySelector('.unread-label')).not.toBeNull();
        expect(screen.getByRole('link').textContent).toBe('Feedback (new)');

        nav = navWith(false);
        rerender(<BottomNav />);

        expect(container.querySelector('.unread-label')).toBeNull();
        expect(screen.getByRole('link').textContent).toBe('Feedback');
    });

    it('marks Admin the same way while there is something to review', () => {
        const account = (notifications) => ({ label: 'me', notifications, items: [{ key: 'admin', label: 'Admin', href: '/admin', shell: true }] });
        nav = { ...navWith(false), account: account(1) };
        const { rerender } = render(<BottomNav />);

        expect(screen.getByText('Admin').className).toBe('unread-label');

        nav = { ...navWith(false), account: account(0) };
        rerender(<BottomNav />);

        expect(screen.getByText('Admin').className).not.toContain('unread-label');
    });
});
