// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const { router, post, postJson } = vi.hoisted(() => ({ router: { visit: vi.fn(), get: vi.fn(), post: vi.fn() }, post: vi.fn(), postJson: vi.fn() }));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ children, ...props }) => <a {...props}>{children}</a>,
    router,
    useForm: (data) => ({ data, errors: {}, processing: false, post: (url) => post(url, data) }),
}));
vi.mock('../components/utils/http', () => ({ postJson }));

const { setHost } = await import('../components/host/host');
const { default: NavigraphLink } = await import('../components/ui/NavigraphLink');
const { default: SimbriefLink } = await import('../components/ui/SimbriefLink');
const { default: Account } = await import('../pages/Account');
const { default: Connect } = await import('../pages/Connect');
const { default: EfbxConnect } = await import('../pages/EfbxConnect');
const { default: EfbxContinue } = await import('../pages/EfbxContinue');

const CODES = { device_code: 'd1', user_code: 'ABCD-EFGH', verification_uri: 'https://w2f.test/connect', verification_uri_complete: 'https://w2f.test/connect?code=ABCD-EFGH', interval: 5 };
const answers = (...bodies) => bodies.forEach((body) => postJson.mockResolvedValueOnce({ ok: true, json: async () => body }));
const pass = (seconds) => act(() => vi.advanceTimersByTimeAsync(seconds * 1000));

beforeEach(() => {
    vi.useFakeTimers();
    vi.stubGlobal('route', (name, id) => (id ? `${name}/${id}` : name));
});
afterEach(() => {
    cleanup();
    setHost({});
    vi.useRealTimers();
    vi.unstubAllGlobals();
    vi.resetAllMocks();
});

describe('EfbxConnect', () => {
    it('shows the code, waits for the approval, and goes on to the page that was asked for', async () => {
        const signIn = vi.fn(async () => {});
        setHost({ signIn });
        answers(CODES, { error: 'authorization_pending' }, { access_token: 't1' });
        render(<EfbxConnect next="/lists" />);
        await pass(0);
        expect(screen.getByText('ABCD-EFGH')).toBeTruthy();
        expect(screen.getByText('w2f.test/connect')).toBeTruthy();

        await pass(5);
        expect(signIn).not.toHaveBeenCalled();
        await pass(5);
        expect(postJson).toHaveBeenLastCalledWith('api.efbx.device.token', { device_code: 'd1' });
        expect(signIn).toHaveBeenCalledWith('t1');
        expect(router.visit).toHaveBeenCalledWith('/lists', { replace: true });

        await pass(60);
        expect(postJson).toHaveBeenCalledTimes(3);
    });

    it('polls slower when told to, and keeps on after a lost connection', async () => {
        answers(CODES, { error: 'slow_down' });
        postJson.mockRejectedValueOnce(new Error('offline'));
        answers({ error: 'authorization_pending' });
        render(<EfbxConnect next="/" />);
        await pass(5);
        await pass(9);
        expect(postJson).toHaveBeenCalledTimes(2);
        await pass(1);
        expect(postJson).toHaveBeenCalledTimes(3);
        await pass(10);
        expect(postJson).toHaveBeenCalledTimes(4);
    });

    it('offers a new code when this one expires', async () => {
        answers(CODES, { error: 'expired_token' }, { ...CODES, user_code: 'WXYZ-2345' });
        render(<EfbxConnect next="/" />);
        await pass(5);
        fireEvent.click(screen.getByRole('button', { name: 'Get a new code' }));
        await pass(0);

        expect(screen.getByText('WXYZ-2345')).toBeTruthy();
    });

    it('stops polling once left', async () => {
        answers(CODES);
        const { unmount } = render(<EfbxConnect next="/" />);
        await pass(0);
        unmount();
        await pass(60);

        expect(postJson).toHaveBeenCalledOnce();
    });
});

describe('Connect', () => {
    it('looks a typed code up first', () => {
        render(<Connect request={null} typed="" invalid={false} />);
        fireEvent.change(screen.getByLabelText('Code shown in efbX'), { target: { value: 'abcd-efgh' } });
        fireEvent.click(screen.getByRole('button', { name: 'Continue' }));

        expect(router.get).toHaveBeenCalledWith('connect', { code: 'abcd-efgh' });
    });

    it('connects only after a yes, also when the code came with the link', () => {
        render(<Connect request={{ code: 'ABCD-EFGH', device: 'efbX on iPad' }} typed="ABCD-EFGH" invalid={false} />);
        expect(screen.getByText('efbX on iPad')).toBeTruthy();
        expect(post).not.toHaveBeenCalled();
        fireEvent.click(screen.getByRole('button', { name: 'Yes, connect' }));

        expect(post).toHaveBeenCalledWith('connect.approve', { code: 'ABCD-EFGH' });
    });
});

it('EfbxContinue links to the website for what efbX cannot do', () => {
    render(<EfbxContinue action="register" url="https://w2f.test/register" />);

    expect(screen.getByRole('link', { name: 'w2f.test/register' }).getAttribute('href')).toBe('https://w2f.test/register');
});

it('Account lists connected devices and disconnects one after a confirmation', () => {
    const confirm = vi.fn().mockReturnValueOnce(false).mockReturnValueOnce(true);
    vi.stubGlobal('confirm', confirm);
    window.confirm = confirm;
    render(<Account recoveryUrl="/account/recovery" devices={[{ id: 7, name: 'efbX on iPad', current: true, connectedAt: 'today', lastUsedAt: null }]} />);
    expect(screen.getByText(/this device/)).toBeTruthy();
    const button = screen.getByRole('button', { name: 'Disconnect' });
    fireEvent.click(button);
    expect(router.post).not.toHaveBeenCalled();
    fireEvent.click(button);

    expect(router.post).toHaveBeenCalledWith('connect.disconnect/7');
});

describe('SimbriefLink', () => {
    it('is a link on the website, and opens efbX\'s own app in efbX', () => {
        const { unmount } = render(<SimbriefLink direction="departure" icao="EGLL" destination="ENGM" />);
        expect(screen.getByRole('link').getAttribute('href')).toContain('simbrief.com');
        unmount();

        const openApp = vi.fn();
        setHost({ canOpenApp: () => true, openApp });
        render(<SimbriefLink direction="departure" icao="EGLL" destination="ENGM" />);
        fireEvent.click(screen.getByRole('button'));
        expect(openApp).toHaveBeenCalledWith('simbrief');
    });
});

describe('NavigraphLink', () => {
    it('is a plain link on the website', () => {
        render(<NavigraphLink icao="ENGM" />);

        expect(fireEvent.click(screen.getByRole('link'))).toBe(true);
    });

    it('explains itself first in efbX', () => {
        const ask = vi.fn();
        const openLink = vi.fn();
        setHost({ ask, openLink });
        render(<NavigraphLink icao="ENGM" />);

        expect(fireEvent.click(screen.getByRole('link'))).toBe(false);
        expect(openLink).not.toHaveBeenCalled();
        ask.mock.calls[0][1]();
        expect(openLink).toHaveBeenCalledWith(expect.stringContaining('navigraph.com/airport/ENGM'));
    });
});
