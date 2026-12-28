<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LoginPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_page_returns_ok(): void
    {
        $this->get('/login')->assertOk();
    }

    public function test_login_page_uses_the_auth_layout_not_ops_dashboard(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertSee('auth-layout', false)
            ->assertSee('auth-form', false)
            ->assertSee('auth-body', false)
            ->assertSee('family=Geist', false)
            ->assertSee(__('auth.heading'), false)
            ->assertSee(__('auth.lede'), false)
            ->assertSee('name="email"', false)
            ->assertSee('name="password"', false)
            ->assertSee('name="remember"', false)
            ->assertDontSee('ops-shell', false)
            ->assertDontSee('kpi-card', false)
            ->assertDontSee('ops-nav', false);
    }

    public function test_a_failed_login_is_explained_in_the_panel_language(): void
    {
        foreach (['tr', 'en'] as $locale) {
            $this->assertNotSame('auth.failed', __('auth.failed', [], $locale));
            $this->assertStringContainsString('7', __('auth.throttle', ['seconds' => 7], $locale));
        }

        $this->from('/login')
            ->post('/login', ['email' => 'nobody@example.test', 'password' => 'wrong'])
            ->assertRedirect('/login')
            ->assertSessionHasErrors(['email' => __('auth.failed')]);
    }

    public function test_guests_are_redirected_from_ops_home(): void
    {
        $this->get('/')->assertRedirect(route('login'));
    }
}
