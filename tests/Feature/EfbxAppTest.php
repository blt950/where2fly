<?php

namespace Tests\Feature;

use App\Models\EfbxDeviceCode;
use App\Models\User;
use App\Models\UserList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Vite;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\PersonalAccessToken;
use RyanChandler\LaravelCloudflareTurnstile\Facades\Turnstile;
use Tests\TestCase;

/**
 * The efbX app on the website's own routes: token and session in headers, from another origin.
 */
class EfbxAppTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'http://localhost:3000'; // one Sanctum treats as our own frontend by default

    private ?string $session = null;

    /**
     * A request as the app sends it, keeping the session id it's given
     */
    private function app(string $method, string $uri, array $data = [], ?string $token = null, string $page = '/', array $headers = []): TestResponse
    {
        // Each request resolves its user afresh, as it would in its own process
        Auth::forgetGuards();

        $response = $this->json($method, $uri, $data, array_filter([
            'Accept' => str_starts_with($uri, '/api/') ? 'application/json' : 'text/html, application/xhtml+xml',
            'X-W2F-App' => 'efbx/1.0.0',
            'X-W2F-Page' => $page,
            'X-W2F-Session' => $this->session,
            'Authorization' => $token ? "Bearer {$token}" : null,
            'Origin' => self::ORIGIN,
            'Referer' => self::ORIGIN . '/',
            ...$headers,
        ]));

        $this->session = $response->headers->get('X-W2F-Session') ?? $this->session;

        return $response;
    }

    private function token(User $user): string
    {
        return $user->createToken('efbX on iPad')->plainTextToken;
    }

    // -------------------------------------------------------------------------
    // Session and login
    // -------------------------------------------------------------------------

    public function test_errors_and_old_input_survive_the_redirect_back_to_the_apps_page(): void
    {
        $token = $this->token(User::factory()->create());

        $this->app('POST', '/lists/create', ['name' => 'My list'], $token, '/lists/create?from=menu')
            ->assertRedirect('/lists/create?from=menu');

        $this->assertNotNull($this->session);

        $this->app('GET', '/lists/create?from=menu', token: $token)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('ListForm')->has('errors.color'));
    }

    public function test_an_unused_session_id_is_kept_so_a_followed_redirect_finds_its_session(): void
    {
        // Unknown to the server: picked by the app at start, or expired since
        $this->session = $id = str_repeat('a1', 20);

        $this->app('GET', '/lists')->assertRedirect(route('login'))->assertHeader('X-W2F-Session', $id);
        $this->app('GET', '/login')->assertInertia(fn (Assert $page) => $page->component('EfbxConnect')->where('next', '/lists'));
    }

    public function test_a_page_that_is_not_a_path_never_becomes_the_redirect_target(): void
    {
        $token = $this->token(User::factory()->create());

        foreach (['//evil.test/x', '/\\evil.test', 'https://evil.test/'] as $page) {
            $this->assertSame(url('/') . '/', $this->app('POST', '/lists/create', [], $token, $page)->headers->get('Location'));
        }
    }

    public function test_a_token_signs_in_on_pages_and_on_the_api(): void
    {
        $user = User::factory()->create();
        $token = $this->token($user);

        $this->app('GET', '/lists', token: $token)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('nav.account.label', $user->username));
        $this->app('GET', '/api/lists/airports', token: $token)->assertOk();

        $list = UserList::create(['name' => 'Mine', 'user_id' => $user->id, 'public' => false, 'color' => '#ffffff']);
        $list->airports()->attach($this->airports['EGLL']);

        $card = ['primaryAirport' => null, 'secondaryAirport' => $this->airports['EGLL']->id, 'reverseDirection' => null];
        $this->app('POST', '/api/airport', $card, $token)->assertOk()->assertJsonCount(1, 'data.lists');
        $this->app('POST', '/api/airport', $card)->assertOk()->assertJsonCount(0, 'data.lists');
    }

    public function test_a_dead_token_is_a_guest_and_the_app_is_told(): void
    {
        $user = User::factory()->create();
        $revoked = $this->token($user);
        $user->tokens()->delete();
        $idle = $this->token($user);
        PersonalAccessToken::query()->update(['last_used_at' => now()->subDays(User::TOKEN_IDLE_DAYS + 1)]);

        foreach ([$revoked, $idle] as $token) {
            $this->app('GET', '/lists', token: $token)->assertRedirect(route('login'))->assertHeader('X-W2F-Token', 'invalid');
        }

        $this->app('GET', '/top')->assertOk()->assertHeaderMissing('X-W2F-Token');
    }

    public function test_neither_a_website_session_nor_its_cookie_signs_the_app_in(): void
    {
        $user = User::factory()->create();
        $login = Auth::guard('web')->getName();

        $this->withSession([$login => $user->id]);
        $website = $this->app['session.store']->getId();
        $this->app['session.store']->save();

        $this->session = $website;
        $this->withCookie(config('session.cookie'), $website)->app('GET', '/lists')->assertRedirect(route('login'));

        $this->assertNotSame($website, $this->session);
    }

    public function test_the_website_gets_no_session_header(): void
    {
        $this->get('/top')->assertOk()->assertHeaderMissing('X-W2F-Session')->assertCookie(config('session.cookie'));
    }

    public function test_logging_out_ends_this_token_only(): void
    {
        $user = User::factory()->create(['remember_token' => 'kept']);
        $token = $this->token($user);
        $other = $this->token($user);

        $this->app('GET', '/logout', token: $token)->assertRedirect(route('front'));

        $this->assertSame('kept', $user->fresh()->remember_token);
        $this->app('GET', '/lists', token: $token)->assertRedirect(route('login'));
        $this->app('GET', '/lists', token: $other)->assertOk();
    }

    public function test_another_user_can_sign_in_within_the_same_session(): void
    {
        foreach (['first-password', 'second-password'] as $password) {
            $token = $this->token(User::factory()->create(['password' => $password]));

            $this->app('GET', '/lists', token: $token)->assertOk();
            $this->app('GET', '/lists', token: $token)->assertOk();
        }
    }

    public function test_pages_answer_other_origins_without_credentials(): void
    {
        $this->app('GET', '/top')->assertHeader('Access-Control-Allow-Origin', '*')->assertHeaderMissing('Access-Control-Allow-Credentials');

        $this->call('OPTIONS', '/lists/create', server: [
            'HTTP_ORIGIN' => self::ORIGIN,
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization,x-inertia,x-w2f-app,x-w2f-session',
        ])->assertNoContent()->assertHeader('Access-Control-Allow-Origin', '*');
    }

    // -------------------------------------------------------------------------
    // Signing in with a code
    // -------------------------------------------------------------------------

    public function test_the_whole_sign_in(): void
    {
        $user = User::factory()->create();

        $codes = $this->app('POST', '/api/efbx/device', headers: ['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0)'])->assertOk()->json();
        $this->assertMatchesRegularExpression('/^[B-Z]{4}-[B-Z]{4}$/', $codes['user_code']);

        $poll = fn () => $this->app('POST', '/api/efbx/device/token', ['device_code' => $codes['device_code']]);
        $poll()->assertStatus(400)->assertJson(['error' => 'authorization_pending']);
        $poll()->assertStatus(400)->assertJson(['error' => 'slow_down']);

        // Typed sloppily on the website
        Auth::forgetGuards();
        $this->actingAs($user)->get('/connect?code=' . strtolower(str_replace('-', ' ', $codes['user_code'])))
            ->assertInertia(fn (Assert $page) => $page->component('Connect')
                ->where('request', ['code' => $codes['user_code'], 'device' => 'efbX on Windows']));
        $this->post('/connect', ['code' => $codes['user_code']])->assertRedirect(route('user.account'));

        $token = $poll()->assertOk()->json('access_token');
        $this->app('GET', '/account', token: $token)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('devices', 1)->where('devices.0.name', 'efbX on Windows')->where('devices.0.current', true));

        // Given out once
        $poll()->assertStatus(400)->assertJson(['error' => 'expired_token']);
    }

    public function test_opening_the_qr_link_alone_approves_nothing(): void
    {
        [$code] = EfbxDeviceCode::issue('efbX');

        $this->get('/connect?code=' . $code->formatted())->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->get('/connect?code=' . $code->formatted())->assertOk();

        $this->assertNull($code->fresh()->user_id);
    }

    public function test_a_new_user_returns_to_the_scanned_code_after_confirming_their_email(): void
    {
        Turnstile::fake();
        Notification::fake();
        [$code] = EfbxDeviceCode::issue('efbX');
        $connect = route('connect', ['code' => $code->formatted()]);

        $this->get($connect)->assertRedirect(route('login'));
        $this->post('/register', [
            'username' => 'pilot', 'email' => 'pilot@example.com', 'password' => 'new-password', 'password_confirmation' => 'new-password',
            'privacy_policy' => '1', 'cf-turnstile-response' => Turnstile::dummy(),
        ])->assertRedirect(route('front'));

        $user = User::firstWhere('username', 'pilot');
        $link = URL::temporarySignedRoute('verification.verify', now()->addHour(), ['id' => $user->id, 'hash' => sha1($user->email)]);

        // A fresh user for each request, as in its own process
        Auth::forgetGuards();
        $this->get($link)->assertRedirect($connect);
        Auth::forgetGuards();
        $this->get($connect)->assertInertia(fn (Assert $page) => $page->component('Connect')->where('request.code', $code->formatted()));
    }

    public function test_an_expired_or_taken_code_cannot_be_approved(): void
    {
        $first = User::factory()->create();
        [$taken] = EfbxDeviceCode::issue('efbX');
        $taken->update(['user_id' => $first->id]);
        [$expired, $secret] = EfbxDeviceCode::issue('efbX');
        $expired->update(['expires_at' => now()->subMinute()]);

        $this->actingAs(User::factory()->create());

        foreach ([$taken, $expired] as $code) {
            $this->post('/connect', ['code' => $code->user_code])->assertRedirect(route('connect'))->assertSessionHas('error');
        }

        $this->assertSame($first->id, $taken->fresh()->user_id);
        $this->assertNull($expired->fresh()->user_id);
        $this->app('POST', '/api/efbx/device/token', ['device_code' => $secret])->assertJson(['error' => 'expired_token']);
    }

    public function test_an_unverified_user_cannot_approve(): void
    {
        [$code] = EfbxDeviceCode::issue('efbX');

        $this->actingAs(User::factory()->unverified()->create())->post('/connect', ['code' => $code->user_code]);

        $this->assertNull($code->fresh()->user_id);
    }

    public function test_starting_and_guessing_are_rate_limited(): void
    {
        foreach (range(1, 10) as $i) {
            $this->app('POST', '/api/efbx/device')->assertOk();
        }
        $this->app('POST', '/api/efbx/device')->assertTooManyRequests();

        Auth::forgetGuards();
        $this->actingAs(User::factory()->create());
        foreach (range(1, 15) as $i) {
            $this->get('/connect?code=BBBBBBBB')->assertOk();
        }
        $this->get('/connect?code=BBBBBBBB')->assertTooManyRequests();
    }

    public function test_the_page_that_asked_for_a_login_is_used_once(): void
    {
        $next = fn (string $path) => $this->app('GET', '/login')->assertInertia(fn (Assert $page) => $page->where('next', $path));

        $this->app('GET', '/lists')->assertRedirect(route('login'));
        $next('/lists');

        $token = $this->token(User::factory()->create());
        $this->app('GET', '/logout', token: $token);
        $next('/');
    }

    public function test_a_login_never_leads_to_the_admin_page(): void
    {
        $this->app('GET', '/admin')->assertRedirect(route('login'));

        $this->app('GET', '/login')->assertInertia(fn (Assert $page) => $page->where('next', '/'));
    }

    public function test_the_account_pages_are_replaced_in_the_app_only(): void
    {
        $this->app('GET', '/lists')->assertRedirect(route('login'));
        $this->app('GET', '/login')->assertInertia(fn (Assert $page) => $page->component('EfbxConnect')->where('next', '/lists'));
        $this->app('GET', '/register')->assertInertia(fn (Assert $page) => $page->component('EfbxContinue')->where('url', route('register')));
        $this->app('GET', '/account/recovery')->assertInertia(fn (Assert $page) => $page->component('EfbxContinue'));

        $this->get('/login')->assertInertia(fn (Assert $page) => $page->component('Login'));
        $this->get('/register')->assertInertia(fn (Assert $page) => $page->component('Register'));
    }

    // -------------------------------------------------------------------------
    // Ending sign-ins
    // -------------------------------------------------------------------------

    public function test_a_user_disconnects_their_own_devices_only(): void
    {
        $user = User::factory()->create();
        $this->token($user);
        $this->token($stranger = User::factory()->create());

        $this->actingAs($user)->post('/account/devices/' . $stranger->tokens()->value('id') . '/disconnect');
        $this->assertSame(1, $stranger->tokens()->count());

        $this->post('/account/devices/' . $user->tokens()->value('id') . '/disconnect')->assertRedirect(route('user.account'));
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_resetting_the_password_or_deleting_the_account_ends_every_token(): void
    {
        $user = User::factory()->create();
        $this->token($user);

        $this->post('/account/recovery/reset', [
            'token' => app('auth.password.broker')->createToken($user), 'email' => $user->email,
            'password' => 'new-password', 'password_confirmation' => 'new-password',
        ])->assertRedirect(route('login'));
        $this->assertSame(0, PersonalAccessToken::count());

        $this->token($user);
        $this->actingAs($user)->post('/account/delete');
        $this->assertSame(0, PersonalAccessToken::count());
    }

    public function test_the_cleanup_removes_what_has_run_out(): void
    {
        $user = User::factory()->create();
        [$old] = EfbxDeviceCode::issue('efbX');
        $old->update(['expires_at' => now()->subMinute()]);
        EfbxDeviceCode::issue('efbX');

        $this->token($user);
        PersonalAccessToken::query()->update(['created_at' => now()->subDays(User::TOKEN_IDLE_DAYS + 1)]);
        $this->token($user);

        $this->artisan('cleanup:efbx-tokens')->assertSuccessful();

        $this->assertSame(1, EfbxDeviceCode::count());
        $this->assertSame(1, PersonalAccessToken::count());
    }

    // -------------------------------------------------------------------------
    // Start-up
    // -------------------------------------------------------------------------

    public function test_boot_tells_the_app_what_the_website_has_in_its_html(): void
    {
        config(['umami.website_id_dev' => 'umami-dev', 'sentry.dsn' => 'https://key@sentry.test/1']);

        $boot = $this->get('/efbx/boot', ['Origin' => self::ORIGIN])
            ->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', '*')
            ->assertCookieMissing(config('session.cookie'))
            ->assertJsonPath('umami', 'umami-dev')
            ->assertJsonPath('sentry.dsn', 'https://key@sentry.test/1')
            ->assertJsonPath('ziggy.routes.login.uri', 'login');

        $this->assertStringContainsString('no-store', $boot->headers->get('Cache-Control'));
        $this->assertMatchesRegularExpression('#^https?://.+/efbx[^/]*\.js\w*$#', $boot->json('script'));

        // The version has to be the one the first page is checked against
        $this->app('GET', '/top', headers: ['X-Inertia' => 'true', 'X-Inertia-Version' => $boot->json('version')])->assertOk();
    }

    public function test_the_app_reports_to_the_websites_statistics_in_production(): void
    {
        config(['umami.website_id_prod' => 'umami-prod', 'umami.website_id_dev' => 'umami-dev']);
        $this->app->detectEnvironment(fn () => 'production');

        $this->get('/efbx/boot')->assertOk()->assertJsonPath('umami', 'umami-prod');
    }

    public function test_boot_gives_the_build_also_while_the_dev_server_runs(): void
    {
        $hot = tempnam(sys_get_temp_dir(), 'hot');
        file_put_contents($hot, 'http://127.0.0.1:5173');
        Vite::useHotFile($hot);

        $script = $this->get('/efbx/boot')->assertOk()->json('script');
        unlink($hot);

        $this->assertMatchesRegularExpression('#/build/assets/efbx-[^/]+\.js$#', $script);
    }

    public function test_a_device_is_named_after_its_platform(): void
    {
        $name = function (string $agent): string {
            $this->app('POST', '/api/efbx/device', headers: ['User-Agent' => $agent])->assertOk();

            return EfbxDeviceCode::latest('id')->value('device');
        };

        $this->assertSame('efbX on iPad', $name('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 efbX-Remote-App'));
        $this->assertSame('efbX on Mac', $name('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Safari/605.1.15'));
        $this->assertSame('efbX on Windows', $name('Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/159.0.0.0 Safari/537.36 Edg/159.0.0.0 efbX-WebView'));
        $this->assertSame('efbX', $name('curl/8.0'));
    }
}
