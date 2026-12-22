<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustHosts;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\TestCase;

class UserAccountTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Fake the Cloudflare Turnstile siteverify endpoint so registration and
     * login validators do not make real HTTP calls during tests.
     */
    private function fakeTurnstile(): void
    {
        Http::fake([
            'https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response([
                'success' => true,
                'error-codes' => [],
            ], 200),
        ]);
    }

    private function breakMail(): void
    {
        Mail::extend('broken', fn () => new class extends AbstractTransport
        {
            protected function doSend(SentMessage $message): void
            {
                throw new TransportException('530 Authentication required');
            }

            public function __toString(): string
            {
                return 'broken';
            }
        });
        config(['mail.mailers.broken' => ['transport' => 'broken'], 'mail.default' => 'broken']);
    }

    // -------------------------------------------------------------------------
    // Registration page
    // -------------------------------------------------------------------------

    public function test_registration_page_loads(): void
    {
        $response = $this->get('/register');

        $response->assertStatus(200);
    }

    // -------------------------------------------------------------------------
    // User registration
    // -------------------------------------------------------------------------

    public function test_user_can_register(): void
    {
        $this->fakeTurnstile();

        $response = $this->post('/register', [
            'username' => 'testuser',
            'email' => 'testuser@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'cf-turnstile-response' => 'DUMMY',
            'privacy_policy' => '1',
        ]);

        $response->assertRedirect(route('front'));
        $this->assertDatabaseHas('users', ['username' => 'testuser']);
    }

    public function test_an_unverified_user_is_asked_to_verify_also_right_after_registering(): void
    {
        $this->get('/register')->assertOk();
        $this->actingAs(User::factory()->unverified()->create());

        $this->get('/lists/create')->assertRedirect(route('verification.notice'));
        $this->get(route('verification.notice'))->assertRedirect(route('front'))->assertSessionHas('error')->assertSessionMissing('success');
    }

    public function test_registration_survives_a_mail_outage(): void
    {
        $this->fakeTurnstile();
        $this->breakMail();

        $this->post('/register', [
            'username' => 'testuser',
            'email' => 'testuser@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'cf-turnstile-response' => 'DUMMY',
            'privacy_policy' => '1',
        ])->assertRedirect(route('front'))->assertSessionHas('warning');

        $this->assertAuthenticatedAs(User::firstWhere('username', 'testuser'));

        // The page then offers to send it again, which says so when that fails too
        Auth::forgetGuards();
        $this->get('/')->assertInertia(fn (Assert $page) => $page->where('alerts.verification.email', 'testuser@example.com'));
        $this->post(route('verification.send'))->assertRedirect()->assertSessionHas('error');
    }

    public function test_registration_fails_with_short_password(): void
    {
        $this->fakeTurnstile();

        $response = $this->post('/register', [
            'username' => 'testuser',
            'email' => 'testuser@example.com',
            'password' => 'short',
            'password_confirmation' => 'short',
            'cf-turnstile-response' => 'DUMMY',
            'privacy_policy' => '1',
        ]);

        $response->assertSessionHasErrors('password');
        $this->assertDatabaseMissing('users', ['username' => 'testuser']);
    }

    public function test_registration_fails_with_mismatched_passwords(): void
    {
        $this->fakeTurnstile();

        $response = $this->post('/register', [
            'username' => 'testuser',
            'email' => 'testuser@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'DifferentPassword!',
            'cf-turnstile-response' => 'DUMMY',
            'privacy_policy' => '1',
        ]);

        $response->assertSessionHasErrors('password');
        $this->assertDatabaseMissing('users', ['username' => 'testuser']);
    }

    public function test_registration_fails_with_duplicate_username(): void
    {
        $this->fakeTurnstile();

        User::factory()->create(['username' => 'existinguser']);

        $response = $this->post('/register', [
            'username' => 'existinguser',
            'email' => 'new@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'cf-turnstile-response' => 'DUMMY',
            'privacy_policy' => '1',
        ]);

        $response->assertSessionHasErrors('username');
    }

    public function test_registration_fails_with_duplicate_email(): void
    {
        $this->fakeTurnstile();

        User::factory()->create(['email' => 'taken@example.com']);

        $response = $this->post('/register', [
            'username' => 'brandnewuser',
            'email' => 'taken@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'cf-turnstile-response' => 'DUMMY',
            'privacy_policy' => '1',
        ]);

        $response->assertSessionHasErrors('email');
    }

    public function test_a_username_cannot_be_an_email_address_but_existing_ones_still_log_in(): void
    {
        $this->fakeTurnstile();

        $this->post('/register', [
            'username' => 'someone@example.com',
            'email' => 'testuser@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'cf-turnstile-response' => 'DUMMY',
            'privacy_policy' => '1',
        ])->assertSessionHasErrors(['username' => 'The username can\'t contain an @.']);
        $this->assertDatabaseMissing('users', ['username' => 'someone@example.com']);

        $user = User::factory()->create(['username' => 'old@name']);
        $this->post('/login', ['username' => 'old@name', 'password' => 'password', 'cf-turnstile-response' => 'DUMMY']);
        $this->assertAuthenticatedAs($user);
    }

    public function test_registration_fails_without_privacy_policy_acceptance(): void
    {
        $this->fakeTurnstile();

        $response = $this->post('/register', [
            'username' => 'testuser',
            'email' => 'testuser@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'cf-turnstile-response' => 'DUMMY',
            // privacy_policy intentionally omitted
        ]);

        $response->assertSessionHasErrors('privacy_policy');
    }

    public function test_registration_is_blocked_for_authenticated_users(): void
    {
        $this->fakeTurnstile();

        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/register', [
            'username' => 'anotheruser',
            'email' => 'another@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'cf-turnstile-response' => 'DUMMY',
            'privacy_policy' => '1',
        ]);

        // The route has 'guest' middleware, so authenticated users are redirected
        $response->assertRedirect();
        $this->assertDatabaseMissing('users', ['username' => 'anotheruser']);
    }

    // -------------------------------------------------------------------------
    // Login page
    // -------------------------------------------------------------------------

    public function test_login_page_loads(): void
    {
        $response = $this->get('/login');

        $response->assertStatus(200);
    }

    // -------------------------------------------------------------------------
    // Login
    // -------------------------------------------------------------------------

    public function test_user_can_login(): void
    {
        $this->fakeTurnstile();

        $user = User::factory()->create([
            'username' => 'loginuser',
            'password' => bcrypt('Password123!'),
        ]);

        $response = $this->post('/login', [
            'username' => 'loginuser',
            'password' => 'Password123!',
            'cf-turnstile-response' => 'DUMMY',
        ]);

        $response->assertRedirect(route('front'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_user_can_login_with_email(): void
    {
        $this->fakeTurnstile();

        $user = User::factory()->create([
            'email' => 'emaillogin@example.com',
            'password' => bcrypt('Password123!'),
        ]);

        $response = $this->post('/login', [
            'username' => 'emaillogin@example.com',
            'password' => 'Password123!',
            'cf-turnstile-response' => 'DUMMY',
        ]);

        $response->assertRedirect(route('front'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_login_fails_with_wrong_password(): void
    {
        $this->fakeTurnstile();

        User::factory()->create([
            'username' => 'loginuser',
            'password' => bcrypt('CorrectPassword!'),
        ]);

        $response = $this->post('/login', [
            'username' => 'loginuser',
            'password' => 'WrongPassword!',
            'cf-turnstile-response' => 'DUMMY',
        ]);

        $response->assertSessionHas('error');
        $this->assertGuest();
    }

    public function test_login_fails_with_nonexistent_username(): void
    {
        $this->fakeTurnstile();

        $response = $this->post('/login', [
            'username' => 'nobody',
            'password' => 'Password123!',
            'cf-turnstile-response' => 'DUMMY',
        ]);

        $response->assertSessionHas('error');
        $this->assertGuest();
    }

    // -------------------------------------------------------------------------
    // Logout
    // -------------------------------------------------------------------------

    public function test_user_can_logout(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/logout');

        $response->assertRedirect(route('front'));
        $this->assertGuest();
    }

    // -------------------------------------------------------------------------
    // Account deletion
    // -------------------------------------------------------------------------

    public function test_user_can_delete_own_account(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/account/delete');

        $response->assertRedirect(route('front'));
        $this->assertDatabaseMissing('users', ['id' => $user->id]);
    }

    public function test_guest_cannot_access_delete_account_route(): void
    {
        $response = $this->post('/account/delete');

        $response->assertRedirect(route('login'));
    }

    // -------------------------------------------------------------------------
    // Account settings page
    // -------------------------------------------------------------------------

    public function test_account_settings_requires_auth(): void
    {
        $response = $this->get('/account');

        $response->assertRedirect(route('login'));
    }

    public function test_authenticated_user_can_view_account_settings(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->withSession(['url.intended' => null])
            ->get('/account');

        $response->assertStatus(200);
        $response->assertInertia(fn ($page) => $page->component('Account')->where('recoveryUrl', '/account/recovery'));
    }

    public function test_asking_for_a_reset_link_never_tells_who_has_an_account(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        // Known, asked for again too soon, and unknown
        $answers = collect([$user->email, $user->email, 'nobody@example.com'])->map(function (string $email) {
            $this->from('/account/recovery')->post('/account/recovery', ['email' => $email])
                ->assertRedirect('/account/recovery')->assertSessionMissing('error');

            return session('success');
        });

        $this->assertCount(1, $answers->unique());
        $this->assertNotEmpty($answers->first());
        Notification::assertSentToTimes($user, ResetPassword::class, 1);
    }

    public function test_resetting_the_password_ends_other_sessions_and_remembered_logins(): void
    {
        $this->fakeTurnstile();
        $user = User::factory()->create();
        $recaller = Auth::guard('web')->getRecallerName();

        // Another browser: its session, and its "remember me" cookie
        $login = $this->post('/login', ['username' => $user->username, 'password' => 'password', 'remember' => '1', 'cf-turnstile-response' => 'DUMMY']);
        $session = session()->all();
        $remembered = $login->getCookie($recaller)->getValue();

        $visit = function (array $session, array $cookies = []) {
            Auth::forgetGuards();
            $this->flushSession();
            $this->defaultCookies = $cookies;

            return $this->withSession($session)->get('/account');
        };

        $visit($session)->assertOk();
        $visit([], [$recaller => $remembered])->assertOk();

        $visit([])->assertRedirect(route('login'));
        $this->post('/account/recovery/reset', [
            'token' => Password::createToken($user), 'email' => $user->email,
            'password' => 'new-password', 'password_confirmation' => 'new-password',
        ])->assertRedirect(route('login'));

        $visit($session)->assertRedirect(route('login'));
        $this->assertGuest();
        $visit([], [$recaller => $remembered])->assertRedirect(route('login'));
    }

    public function test_a_forged_host_never_reaches_the_reset_link(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        // Docker's network, where our proxy's requests come from
        $this->withServerVariables(['REMOTE_ADDR' => '172.17.0.1', 'HTTP_X_FORWARDED_HOST' => 'evil.test'])
            ->post(url('/account/recovery'), ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, fn (ResetPassword $notification) => parse_url($notification->toMail($user)->actionUrl, PHP_URL_HOST) === parse_url(config('app.url'), PHP_URL_HOST));
        // The middleware itself steps aside in tests
        $this->assertTrue(app(Kernel::class)->hasMiddleware(TrustHosts::class));
    }

    public function test_a_failed_reset_never_tells_who_has_an_account(): void
    {
        $answers = collect([User::factory()->create()->email, 'nobody@example.com'])->map(function (string $email) {
            $this->post('/account/recovery/reset', [
                'token' => 'wrong', 'email' => $email, 'password' => 'new-password', 'password_confirmation' => 'new-password',
            ]);

            return session('error');
        });

        $this->assertCount(1, $answers->unique());
        $this->assertNotEmpty($answers->first());
    }

    public function test_registration_refuses_a_disposable_email_address(): void
    {
        $this->fakeTurnstile();

        $this->post('/register', [
            'username' => 'throwaway', 'email' => 'someone@mailinator.com', 'password' => 'password123',
            'password_confirmation' => 'password123', 'privacy_policy' => '1', 'cf-turnstile-response' => 'DUMMY',
        ])->assertSessionHasErrors(['email']);

        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['username' => 'throwaway']);
    }

    public function test_only_accounts_unverified_for_a_week_are_cleared(): void
    {
        $this->freezeSecond();
        $abandoned = User::factory()->unverified()->create(['created_at' => now()->subDays(7)->subSecond()]);
        $recent = User::factory()->unverified()->create(['created_at' => now()->subDays(7)]);
        $verified = User::factory()->create(['created_at' => now()->subYear()]);

        $this->artisan('account:clear-unverified')->assertSuccessful();

        $this->assertModelMissing($abandoned);
        $this->assertModelExists($recent);
        $this->assertModelExists($verified);
    }

    public function test_the_last_activity_is_kept_to_five_minutes(): void
    {
        $this->freezeSecond();
        $start = now();
        $user = User::factory()->create();
        $visit = function () use ($user) {
            $this->actingAs($user->fresh())->get('/changelog')->assertOk();

            return $user->fresh();
        };

        $this->assertTrue($visit()->last_activity_at->equalTo($start));

        $this->travel(5)->minutes();
        $this->assertTrue($visit()->last_activity_at->equalTo($start));

        $this->travel(1)->seconds();
        $seen = $visit();
        $this->assertTrue($seen->last_activity_at->equalTo(now()));
        $this->assertTrue($seen->updated_at->equalTo($start));
    }
}
