<?php

namespace Tests\Feature;

use App\Models\MendeleyConnection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MendeleyOAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'mendeley.helper_path' => '/definitely/not/here.py',
            'mendeley.client_id' => 'test-client-id',
            'mendeley.client_secret' => 'test-client-secret',
        ]);
    }

    private function fakeTokenAndProfile(): void
    {
        Http::fake([
            'api.mendeley.com/oauth/token' => Http::response([
                'access_token' => 'access-1',
                'refresh_token' => 'refresh-1',
                'expires_in' => 3600,
                'token_type' => 'bearer',
            ], 200),
            'api.mendeley.com/profiles/me' => Http::response([
                'id' => 'mendeley-user-1',
                'display_name' => 'OAuth User',
                'email' => 'oauth@example.org',
            ], 200),
            'api.mendeley.com/documents*' => Http::response([], 200),
        ]);
    }

    public function test_connect_redirects_to_mendeley_authorize_with_state(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('mendeley.connect'));

        $response->assertRedirect();
        $location = $response->headers->get('Location');

        $this->assertStringStartsWith('https://api.mendeley.com/oauth/authorize?', $location);
        $this->assertStringContainsString('client_id=test-client-id', $location);
        $this->assertStringContainsString('scope=all', $location);
        $this->assertStringContainsString('redirect_uri='.urlencode(route('mendeley.callback')), $location);
        $this->assertMatchesRegularExpression('/[?&]state=[0-9a-f]{32}/', $location);
        $response->assertSessionHas('mendeley_oauth_state');
    }

    public function test_connect_without_oauth_config_redirects_with_error(): void
    {
        config(['mendeley.client_id' => '', 'mendeley.client_secret' => '']);
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('mendeley.connect'));

        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHas('error');
    }

    public function test_callback_rejects_mismatched_state(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->withSession(['mendeley_oauth_state' => 'expected-state'])
            ->get(route('mendeley.callback', ['code' => 'auth-code', 'state' => 'wrong-state']));

        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHas('error');
        $this->assertDatabaseCount('mendeley_connections', 0);
    }

    public function test_callback_handles_user_denial(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->withSession(['mendeley_oauth_state' => 'state-1'])
            ->get(route('mendeley.callback', ['error' => 'access_denied', 'state' => 'state-1']));

        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHas('error');
        $this->assertDatabaseCount('mendeley_connections', 0);
    }

    public function test_callback_exchanges_code_and_stores_encrypted_tokens(): void
    {
        $this->fakeTokenAndProfile();
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->withSession(['mendeley_oauth_state' => 'state-1'])
            ->get(route('mendeley.callback', ['code' => 'auth-code', 'state' => 'state-1']));

        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHas('success');

        $connection = MendeleyConnection::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('oauth', $connection->source);
        $this->assertSame('connected', $connection->status);
        $this->assertSame('access-1', $connection->access_token);
        $this->assertSame('refresh-1', $connection->refresh_token);
        $this->assertNotNull($connection->token_expires_at);
        $this->assertSame('OAuth User', $connection->profile_name);
        $this->assertSame('oauth@example.org', $connection->profile_email);
        $this->assertTrue($connection->auto_sync);

        // Tokens are stored encrypted at rest, not as plaintext.
        $raw = \Illuminate\Support\Facades\DB::table('mendeley_connections')
            ->where('user_id', $user->id)->value('access_token');
        $this->assertStringNotContainsString('access-1', (string) $raw);
    }

    public function test_callback_fails_when_token_exchange_rejected(): void
    {
        Http::fake([
            'api.mendeley.com/oauth/token' => Http::response(['error' => 'invalid_grant'], 400),
        ]);
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->withSession(['mendeley_oauth_state' => 'state-1'])
            ->get(route('mendeley.callback', ['code' => 'bad-code', 'state' => 'state-1']));

        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHas('error');
        $this->assertDatabaseCount('mendeley_connections', 0);
    }

    public function test_disconnect_clears_oauth_tokens(): void
    {
        $user = User::factory()->create();
        MendeleyConnection::factory()->for($user)->create([
            'source' => 'oauth',
            'status' => 'connected',
            'access_token' => 'access-1',
            'refresh_token' => 'refresh-1',
            'token_expires_at' => now()->addHour(),
        ]);

        $response = $this->actingAs($user)->postJson(route('mendeley.disconnect'));

        $response->assertOk()->assertJsonPath('status', 'disconnected');

        $connection = MendeleyConnection::where('user_id', $user->id)->firstOrFail();
        $this->assertNull($connection->access_token);
        $this->assertNull($connection->refresh_token);
        $this->assertNull($connection->token_expires_at);
    }

    public function test_auto_sync_toggle_persists(): void
    {
        $user = User::factory()->create();
        MendeleyConnection::factory()->for($user)->create([
            'source' => 'oauth',
            'status' => 'connected',
            'auto_sync' => true,
        ]);

        $off = $this->actingAs($user)->postJson(route('mendeley.auto-sync'), ['enabled' => false]);
        $off->assertOk()->assertJsonPath('auto_sync', false);
        $this->assertFalse(MendeleyConnection::where('user_id', $user->id)->firstOrFail()->auto_sync);

        $on = $this->actingAs($user)->postJson(route('mendeley.auto-sync'), ['enabled' => true]);
        $on->assertOk()->assertJsonPath('auto_sync', true);
        $this->assertTrue(MendeleyConnection::where('user_id', $user->id)->firstOrFail()->auto_sync);
    }

    public function test_auto_sync_requires_boolean(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('mendeley.auto-sync'), ['enabled' => 'maybe'])
            ->assertStatus(422);
    }

    public function test_status_reports_oauth_fields(): void
    {
        $user = User::factory()->create();
        MendeleyConnection::factory()->for($user)->create([
            'source' => 'oauth',
            'status' => 'connected',
            'access_token' => 'token-1',
            'refresh_token' => 'refresh-1',
            'token_expires_at' => now()->addHour(),
            'auto_sync' => true,
        ]);

        Http::fake([
            'api.mendeley.com/profiles/me' => Http::response([
                'id' => 'mendeley-user-1',
                'display_name' => 'OAuth User',
                'email' => 'oauth@example.org',
            ], 200),
            'api.mendeley.com/documents*' => Http::response([
                ['id' => 'doc-1', 'title' => 'Paper Satu'],
            ], 200),
        ]);

        $response = $this->actingAs($user)->getJson(route('mendeley.status'));

        $response->assertOk()
            ->assertJsonPath('status', 'connected')
            ->assertJsonPath('source', 'oauth')
            ->assertJsonPath('auto_sync', true)
            ->assertJsonPath('oauth_configured', true)
            ->assertJsonPath('profile_name', 'OAuth User')
            ->assertJsonPath('library_count', 1);
    }

    public function test_status_without_oauth_or_helper_is_not_configured(): void
    {
        config(['mendeley.client_id' => '', 'mendeley.client_secret' => '']);
        $user = User::factory()->create();

        $response = $this->actingAs($user)->getJson(route('mendeley.status'));

        $response->assertOk()->assertJsonPath('status', 'not_configured');
        $this->assertDatabaseCount('mendeley_connections', 0);
    }

    public function test_guests_are_redirected_from_oauth_routes(): void
    {
        $this->get(route('mendeley.connect'))->assertRedirect(route('login'));
        $this->get(route('mendeley.callback', ['code' => 'x', 'state' => 'y']))->assertRedirect(route('login'));
    }
}
