<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserSession;
use App\Services\Auth\SocialAuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\ClientRepository;
use Mockery\MockInterface;
use Tests\TestCase;

class ApiTokenTest extends TestCase
{
    use RefreshDatabase;

    private const DEVICE = [
        'client_id' => 'chrome_starter',
        'product_code' => 'starter',
        'device_id' => 'device-1',
        'platform' => 'chrome-extension',
    ];

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $privateKey);
        config([
            'passport.private_key' => $privateKey,
            'passport.public_key' => openssl_pkey_get_details($key)['key'],
        ]);

        $client = app(ClientRepository::class)->createPasswordGrantClient('Test', 'users', confidential: true);
        config([
            'passport.password_client.id' => $client->getKey(),
            'passport.password_client.secret' => $client->plainSecret,
        ]);
        $this->artisan('passport:ensure-social-client')->assertSuccessful();

        $this->user = User::factory()->create();
        $this->mock(SocialAuthService::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('authenticateGoogle')->andReturn($this->user));

        // The controller calls /oauth/token over HTTP; answer it from this application.
        Http::fake(function (ClientRequest $request) {
            $current = request();
            $response = app()->handle(Request::create('/oauth/token', 'POST', $request->data()));
            app()->instance('request', $current);

            return Http::response($response->getContent(), $response->getStatusCode());
        });
    }

    public function test_login_and_refresh_keep_one_device_session(): void
    {
        $login = $this->login();

        $refresh = $this->postJson('/api/v1/auth/refresh', self::DEVICE + ['refresh_token' => $login['refresh_token']])
            ->assertOk();

        $this->assertSame($login['session']['sid'], $refresh['session']['sid']);
        $this->assertNotSame($login['token'], $refresh['token']);
        $this->getJson('/api/v1/auth/me', ['Authorization' => 'Bearer '.$refresh['token']])
            ->assertOk()
            ->assertJsonPath('user.id', $this->user->id);
    }

    public function test_refresh_from_another_device_is_rejected(): void
    {
        $login = $this->login();

        $this->postJson('/api/v1/auth/refresh', ['device_id' => 'device-2', 'refresh_token' => $login['refresh_token']] + self::DEVICE)
            ->assertUnauthorized()
            ->assertJsonPath('error', 'SESSION_MISMATCH');
    }

    public function test_banned_user_cannot_refresh(): void
    {
        $login = $this->login();
        $this->user->update(['banned_at' => now()]);

        $this->postJson('/api/v1/auth/refresh', self::DEVICE + ['refresh_token' => $login['refresh_token']])
            ->assertForbidden()
            ->assertJsonPath('error', 'USER_BANNED');
        $this->assertTrue(UserSession::sole()->isRevoked());
    }

    /**
     * @return array<string, mixed>
     */
    private function login(): array
    {
        return $this->postJson('/api/v1/auth/google', self::DEVICE + ['id_token' => str_repeat('x', 100)])
            ->assertOk()
            ->json();
    }
}
