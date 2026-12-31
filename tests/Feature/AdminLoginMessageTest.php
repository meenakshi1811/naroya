<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class AdminLoginMessageTest extends TestCase
{
    public function test_a_wrong_password_shows_a_message_and_keeps_the_email(): void
    {
        Auth::shouldReceive('guard')->with('web')->andReturnSelf();
        Auth::shouldReceive('attempt')->andReturnFalse();

        $this->followingRedirects()
            ->from('/admin/login')
            ->post('/admin/login', ['email' => 'someone@example.test', 'password' => 'wrong'])
            ->assertOk()
            ->assertSee('Incorrect email or password. Please try again.')
            ->assertSee('value="someone@example.test"', false);
    }

    public function test_the_login_page_shows_no_message_at_first(): void
    {
        $this->get('/admin/login')->assertOk()->assertDontSee('alert-danger');
    }
}
