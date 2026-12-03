<?php

namespace Tests\Unit;

use App\Services\Mendeley\MendeleyOAuthClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MendeleyOAuthClientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'mendeley.client_id' => 'test-client-id',
            'mendeley.client_secret' => 'test-client-secret',
        ]);
    }

    private function client(): MendeleyOAuthClient
    {
        return new MendeleyOAuthClient;
    }

    public function test_is_configured_requires_both_id_and_secret(): void
    {
        $this->assertTrue($this->client()->isConfigured());

        config(['mendeley.client_secret' => '']);
        $this->assertFalse($this->client()->isConfigured());

        config(['mendeley.client_id' => '', 'mendeley.client_secret' => 'test-client-secret']);
        $this->assertFalse($this->client()->isConfigured());
    }

    public function test_authorize_url_contains_client_id_redirect_scope_and_state(): void
    {
        $url = $this->client()->authorizeUrl('state-abc');

        $this->assertStringStartsWith('https://api.mendeley.com/oauth/authorize?', $url);
        $this->assertStringContainsString('client_id=test-client-id', $url);
        $this->assertStringContainsString('scope=all', $url);
        $this->assertStringContainsString('state=state-abc', $url);
        $this->assertStringContainsString('response_type=code', $url);
        $this->assertStringContainsString('redirect_uri='.urlencode(route('mendeley.callback')), $url);
    }

    public function test_exchange_code_posts_form_with_secret_and_returns_tokens(): void
    {
        Http::fake([
            'api.mendeley.com/oauth/token' => Http::response([
                'access_token' => 'access-1',
                'refresh_token' => 'refresh-1',
                'expires_in' => 3600,
                'token_type' => 'bearer',
            ], 200),
        ]);

        $tokens = $this->client()->exchangeCode('auth-code-1');

        $this->assertSame('access-1', $tokens['access_token']);
        $this->assertSame('refresh-1', $tokens['refresh_token']);
        $this->assertSame(3600, $tokens['expires_in']);

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/oauth/token')
                && $request['grant_type'] === 'authorization_code'
                && $request['code'] === 'auth-code-1'
                && $request['client_id'] === 'test-client-id'
                && $request['client_secret'] === 'test-client-secret'
                && $request['redirect_uri'] === route('mendeley.callback');
        });
    }

    public function test_exchange_code_returns_null_when_rejected(): void
    {
        Http::fake([
            'api.mendeley.com/oauth/token' => Http::response(['error' => 'invalid_grant'], 400),
        ]);

        $this->assertNull($this->client()->exchangeCode('bad-code'));
    }

    public function test_refresh_token_posts_refresh_grant(): void
    {
        Http::fake([
            'api.mendeley.com/oauth/token' => Http::response([
                'access_token' => 'access-2',
                'refresh_token' => 'refresh-2',
                'expires_in' => 3600,
            ], 200),
        ]);

        $tokens = $this->client()->refreshToken('refresh-1');

        $this->assertSame('access-2', $tokens['access_token']);
        $this->assertSame('refresh-2', $tokens['refresh_token']);

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/oauth/token')
                && $request['grant_type'] === 'refresh_token'
                && $request['refresh_token'] === 'refresh-1';
        });
    }

    public function test_refresh_token_returns_null_when_rejected(): void
    {
        Http::fake([
            'api.mendeley.com/oauth/token' => Http::response(['error' => 'invalid_grant'], 400),
        ]);

        $this->assertNull($this->client()->refreshToken('stale-refresh'));
    }
}
