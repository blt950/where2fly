<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class LayoutHelpersTest extends TestCase
{
    use RefreshDatabase;

    public function test_flash_messages_reach_the_shell_as_plain_text(): void
    {
        $text = 'List created, however these airports could not be found: <b>XX</b>';

        $this->withSession(['warning' => $text])->get('/top')->assertInertia(fn (Assert $page) => $page
            ->where('alerts.messages.0', ['key' => 'warning', 'variant' => 'warning', 'text' => $text])
            ->where('alerts.verification', null));
    }

    public function test_an_unverified_user_gets_the_verification_notice_unless_a_success_shows(): void
    {
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)->get('/top')->assertInertia(fn (Assert $page) => $page
            ->where('alerts.verification.email', $user->email));

        $this->actingAs($user)->withSession(['success' => 'Done'])->get('/top')->assertInertia(fn (Assert $page) => $page
            ->where('alerts.verification', null));
    }
}
