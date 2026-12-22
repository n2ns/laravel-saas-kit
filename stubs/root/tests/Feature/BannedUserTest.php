<?php

namespace Tests\Feature;

use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Tests\TestCase;

class BannedUserTest extends TestCase
{
    use RefreshDatabase;

    public function test_ban_ends_an_existing_web_session(): void
    {
        $user = User::factory()->create(['banned_at' => now()]);

        $this->actingAs($user)->get('/dashboard')
            ->assertRedirect(route('login'))
            ->assertSessionHas('error');

        $this->assertGuest('web');
    }

    public function test_banned_admin_cannot_open_the_admin_panel(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]))->get('/admin')->assertOk();

        $this->actingAs(User::factory()->create(['is_admin' => true, 'banned_at' => now()]))
            ->get('/admin')
            ->assertForbidden();
    }

    public function test_banned_user_cannot_sign_in_with_google(): void
    {
        $user = User::factory()->create(['banned_at' => now()]);
        $googleUser = (new SocialiteUser)
            ->setRaw(['email_verified' => true])
            ->map(['id' => 'google-1', 'email' => $user->email, 'name' => $user->name]);

        Socialite::shouldReceive('driver->user')->andReturn($googleUser);
        $this->get('/auth/google/callback')->assertRedirect(route('login'))->assertSessionHas('error');
        $this->assertGuest('web');

        Socialite::shouldReceive('driver->stateless->userFromToken')->andReturn($googleUser);
        $this->withUnencryptedCookie('g_csrf_token', 'csrf')
            ->post('/auth/google/one-tap', ['credential' => 'token', 'g_csrf_token' => 'csrf'])
            ->assertRedirect(route('login'))
            ->assertSessionHas('error', 'Your account has been suspended.');
        $this->assertGuest('web');
    }

    public function test_api_key_of_a_banned_user_is_rejected(): void
    {
        $user = User::factory()->create();
        $key = ApiKey::generate($user, 'Test');

        $this->getJson('/api/v1/blog', ['X-Api-Key' => $key])->assertOk();

        $user->update(['banned_at' => now()]);

        $this->getJson('/api/v1/blog', ['X-Api-Key' => $key])->assertUnauthorized();
    }
}
