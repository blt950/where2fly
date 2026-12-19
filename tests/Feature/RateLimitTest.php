<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RateLimitTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Requests let through before the first 429. A form's comes back as a redirect with an alert.
     */
    private function allowed(string $method, string $uri, array $data = []): int
    {
        for ($count = 0; $count < 130; $count++) {
            $response = str_starts_with($uri, '/api/') ? $this->json($method, $uri, $data) : $this->call($method, $uri, $data);

            if ($response->status() === 429 || str_starts_with((string) session('error'), 'Too many attempts')) {
                return $count;
            }
        }

        return $count;
    }

    public static function limits(): array
    {
        return [
            'front page' => ['GET', '/', 40],
            'route search' => ['GET', '/search/routes', 40],
            'top list' => ['GET', '/top', 40],
            'scenery' => ['GET', '/scenery', 30],
            'efbX start' => ['GET', '/efbx/boot', 30],
            'login' => ['POST', '/login', 5, ['username' => 'pilot']],
            'login with a malformed name' => ['POST', '/login', 5, ['username' => ['a']]],
            'register' => ['POST', '/register', 5],
            'recovery' => ['POST', '/account/recovery', 5],
            'reset' => ['POST', '/account/recovery/reset', 5],
            'airport card' => ['POST', '/api/airport', 120],
            'scenery card' => ['POST', '/api/scenery', 40],
            'rest of the API' => ['GET', '/api/user/authenticated', 50],
        ];
    }

    #[DataProvider('limits')]
    public function test_requests_are_limited(string $method, string $uri, int $limit, array $data = []): void
    {
        $this->assertSame($limit, $this->allowed($method, $uri, $data));
    }

    public function test_search_and_top_share_a_limit_and_scenery_has_its_own(): void
    {
        $this->assertSame(40, $this->allowed('GET', '/top'));

        $this->get('/')->assertTooManyRequests();
        $this->get('/scenery')->assertOk();
    }

    public function test_trying_many_names_is_limited_too(): void
    {
        foreach (range(1, 20) as $i) {
            $this->post('/login', ['username' => "pilot{$i}"])->assertSessionMissing('error');
        }

        $this->post('/login', ['username' => 'pilot21'])->assertSessionHas('error');
    }

    public function test_saving_is_limited_per_user(): void
    {
        $this->actingAs(User::factory()->create());
        $this->assertSame(30, $this->allowed('POST', '/lists/create'));

        session()->forget('error');
        $this->actingAs(User::factory()->create())->post('/lists/create')->assertSessionMissing('error');
    }

    public function test_a_limited_page_is_shown_in_the_shell(): void
    {
        $this->allowed('GET', '/top');

        $this->get('/top')->assertTooManyRequests()
            ->assertInertia(fn (Assert $page) => $page->component('Error')->where('status', 429)->has('nav.main'));
    }

    public function test_a_limited_form_goes_back_with_its_input_but_no_password(): void
    {
        $this->allowed('POST', '/login', ['username' => 'pilot']);

        $this->from('/login')->post('/login', ['username' => 'pilot', 'password' => 'secret'])
            ->assertRedirect('/login')
            ->assertSessionHasInput('username', 'pilot')
            ->assertSessionHasErrors('throttle')
            ->assertSessionMissing('_old_input.password');
    }
}
