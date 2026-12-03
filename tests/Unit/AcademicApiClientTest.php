<?php

namespace Tests\Unit;

use App\Services\AcademicSearch\AcademicApiClient;
use App\Services\AcademicSearch\Exceptions\ProviderRateLimitedException;
use App\Services\AcademicSearch\Exceptions\ProviderUnavailableException;
use App\Services\AcademicSearch\PaperNormalizer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AcademicApiClientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'academic.cache_store' => 'array',
            'academic.response_ttl' => 60,
            'academic.providers.openalex.interval_ms' => 0,
            'academic.providers.openalex.attempts' => 2,
            'academic.providers.openalex.mailto' => 'tester@example.org',
        ]);

        Cache::store('array')->flush();
    }

    public function test_successful_response_is_returned_and_cached(): void
    {
        Http::fake(['api.openalex.org/*' => Http::response(['results' => [['id' => 'W1']]])]);

        $client = new AcademicApiClient();
        $first = $client->get('openalex', 'https://api.openalex.org/works', ['search' => 'x']);
        $second = $client->get('openalex', 'https://api.openalex.org/works', ['search' => 'x']);

        $this->assertSame(['results' => [['id' => 'W1']]], $first);
        $this->assertSame($first, $second);
        Http::assertSentCount(1);
    }

    public function test_rate_limit_raises_dedicated_exception_without_endless_retries(): void
    {
        Http::fake(['api.openalex.org/*' => Http::response(
            ['message' => 'Insufficient budget'],
            429,
            ['Retry-After' => '120']
        )]);

        $client = new AcademicApiClient();

        try {
            $client->get('openalex', 'https://api.openalex.org/works', ['search' => 'x']);
            $this->fail('Expected ProviderRateLimitedException');
        } catch (ProviderRateLimitedException $exception) {
            $this->assertSame('openalex', $exception->provider);
            $this->assertSame(120, $exception->retryAfter);
            $this->assertStringContainsString('429', $exception->getMessage());
        }

        Http::assertSentCount(1);
    }

    public function test_server_error_is_retried_then_reported_as_unavailable(): void
    {
        Http::fake(['api.openalex.org/*' => Http::response('boom', 503)]);

        $client = new AcademicApiClient();

        $this->expectException(ProviderUnavailableException::class);
        $client->get('openalex', 'https://api.openalex.org/works', ['search' => 'y']);
    }

    public function test_client_error_is_not_retried(): void
    {
        Http::fake(['api.openalex.org/*' => Http::response(['error' => 'bad request'], 400)]);

        $client = new AcademicApiClient();

        try {
            $client->get('openalex', 'https://api.openalex.org/works', ['search' => 'z']);
            $this->fail('Expected ProviderUnavailableException');
        } catch (ProviderUnavailableException $exception) {
            $this->assertSame(400, $exception->status);
            $this->assertTrue($exception->permanent);
        }

        Http::assertSentCount(1);
    }

    public function test_mailto_and_user_agent_are_sent(): void
    {
        Http::fake(['api.openalex.org/*' => Http::response(['results' => []])]);

        (new AcademicApiClient())->get('openalex', 'https://api.openalex.org/works', ['search' => 'q']);

        Http::assertSent(fn ($request) => str_contains($request->header('User-Agent')[0] ?? '', 'tester@example.org'));
    }

    public function test_doi_is_normalised_from_url_forms(): void
    {
        $this->assertSame('10.1000/xyz', PaperNormalizer::doi('https://doi.org/10.1000/XYZ'));
        $this->assertSame('10.1000/xyz', PaperNormalizer::doi('http://dx.doi.org/10.1000/xyz'));
        $this->assertNull(PaperNormalizer::doi(''));
    }

    public function test_title_key_ignores_punctuation_and_case(): void
    {
        $this->assertSame(
            PaperNormalizer::titleKey('Automated Literature Review!'),
            PaperNormalizer::titleKey('automated   literature review')
        );
    }
}
