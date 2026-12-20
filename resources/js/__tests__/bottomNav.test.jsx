// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';

let nav;

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { nav } }),
    Link: ({ children, href, onSuccess }) => <a href={href} onClick={(event) => { event.preventDefault(); onSuccess?.(); }}>{children}</a>,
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

    it('shows each item\'s own icon, hidden from screen readers, and leaves out GitHub and the donation', () => {
        nav = {
            ...navWith(false),
            community: [
                { key: 'discord', label: 'Discord', href: 'https://discord.test', icon: 'fab fa-discord', external: true },
                { key: 'github', label: 'GitHub', href: 'https://github.test', icon: 'fab fa-github', external: true },
                { key: 'donate', label: 'Buy me a coffee', href: 'https://ko-fi.test', icon: null, external: true },
            ],
        };
        nav.feedback.icon = 'fa-message';
        render(<BottomNav />);
        const icon = (label) => screen.getByText(label).closest('a').querySelector('.menu-icon');

        expect(icon('Feedback').querySelector('i').className).toBe('fa-sharp fa-message');
        expect(icon('Discord').querySelector('i').className).toBe('fab fa-discord');
        expect(screen.queryByText('GitHub')).toBeNull();
        expect(screen.queryByText('Buy me a coffee')).toBeNull();
        expect(icon('Feedback').getAttribute('aria-hidden')).toBe('true');
    });

    it('reports an opened search form, and no other page', () => {
        const link = (key, label) => ({ key, label, href: `/${key}`, shell: true });
        nav = { ...navWith(false), main: [link('search', 'Search'), link('top', 'Top List')] };
        const onSearchOpened = vi.fn();
        render(<BottomNav onSearchOpened={onSearchOpened} />);

        fireEvent.click(screen.getByText('Top List'));
        expect(onSearchOpened).not.toHaveBeenCalled();
        fireEvent.click(screen.getByText('Search'));
        expect(onSearchOpened).toHaveBeenCalledTimes(1);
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
