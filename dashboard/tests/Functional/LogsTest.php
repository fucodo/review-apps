<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Docker\Card;
use App\Security\TokenSigner;
use App\Tests\Support\FakeHttp;
use App\Tests\Unit\ReviewEnvironmentProviderTest as Fixtures;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\Response\MockResponse;

final class LogsTest extends WebTestCase
{
    private const string HOST = 'reviews.example.org';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        FakeHttp::reset();
        $this->client = static::createClient([], ['HTTP_HOST' => self::HOST, 'HTTPS' => 'on']);
        FakeHttp::answer(static fn (string $method, string $url): MockResponse => match (true) {
            str_ends_with($url, '/containers') => FakeHttp::json([
                Fixtures::container('review-mr-42-app-1', Fixtures::mr(42) + ['review.role' => 'app']),
                Fixtures::container('review-mr-42-db-1', Fixtures::mr(42) + ['review.role' => 'service', 'review.service.name' => 'DB']),
                Fixtures::container('review-mr-42-demo-app-1', Fixtures::mr(42, variant: 'demo') + ['review.role' => 'app'], 'exited'),
                Fixtures::container('review-mr-43-app-1', Fixtures::mr(43) + ['review.role' => 'app']),
            ]),
            default => throw new \LogicException("Unexpected request $method $url"),
        });
    }

    protected function tearDown(): void
    {
        FakeHttp::reset();
        parent::tearDown();
    }

    /** The token the logs page hands to its component. */
    private function pageToken(string $query = 'project=group/app&mr=42'): string
    {
        $crawler = $this->client->request('GET', "/logs?$query", server: ['HTTP_X_AUTH_REQUEST_USER' => 'bob']);
        self::assertResponseIsSuccessful();

        return (string) $crawler->filterXPath('//review-logs')->attr('token');
    }

    private function token(int $ttl = 600, string $scope = 'logs', ?Card $card = null): string
    {
        return (new TokenSigner($_SERVER['GATEWAY_SECRET']))->sign($scope, $card ?? Card::fromArray(['project' => 'group/app', 'mr' => 42]), 'bob', $ttl);
    }

    private function json(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    public function testPageIssuesAShortLivedLogsTokenForItsCard(): void
    {
        $claims = FakeHttp::claims($this->pageToken());
        self::assertSame('logs', $claims['scope']);
        self::assertSame('bob', $claims['sub']);
        self::assertSame(['type' => 'mr', 'project' => 'group/app', 'ref' => '42'], $claims['card']);
        self::assertSame(600, $claims['exp'] - $claims['iat']);
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
    }

    public function testPageNeedsACard(): void
    {
        $this->client->request('GET', '/logs?project=group/app');
        self::assertResponseStatusCodeSame(404);
    }

    public function testContainersOfTheCardOnly(): void
    {
        $this->client->request('GET', '/api/logs/containers', server: ['HTTP_X_REVIEW_TOKEN' => $this->pageToken()]);
        self::assertResponseIsSuccessful();
        $data = $this->json();

        self::assertSame(
            [['', 'App', 'review-mr-42-app-1', 'running'], ['', 'DB', 'review-mr-42-db-1', 'running'], ['demo', 'App', 'review-mr-42-demo-app-1', 'exited']],
            array_map(static fn (array $c): array => [$c['variant'], $c['name'], $c['container'], $c['state']], $data['containers']),
        );
    }

    public function testApiRequiresAValidLogsToken(): void
    {
        foreach (['', 'garbage', $this->token(-60), $this->token(scope: 'stop')] as $token) {
            $this->client->request('GET', '/api/logs?container=review-mr-42-app-1', server: ['HTTP_X_REVIEW_TOKEN' => $token]);
            self::assertResponseStatusCodeSame(401);
        }
        self::assertSame([], array_filter(FakeHttp::$requests, static fn (array $r): bool => str_contains($r['url'], '/logs')));
    }

    public function testLogsArePassedThroughWithTheSameToken(): void
    {
        $token = $this->token();
        FakeHttp::answer(static fn (string $method, string $url): MockResponse => FakeHttp::json([
            'container' => 'review-mr-42-app-1', 'state' => 'running',
            'lines' => [['ts' => '2026-12-15T10:00:00.1Z', 'stream' => 'stdout', 'text' => 'hello']],
        ]));

        $this->client->request('GET', '/api/logs?container=review-mr-42-app-1&tail=100&since=2026-12-15T09:00:00Z', server: ['HTTP_X_REVIEW_TOKEN' => $token]);
        self::assertResponseIsSuccessful();
        self::assertSame('hello', $this->json()['lines'][0]['text']);

        [$call] = FakeHttp::$requests;
        self::assertStringStartsWith('http://gateway.test/logs?', $call['url']);
        parse_str((string) parse_url($call['url'], \PHP_URL_QUERY), $query);
        self::assertSame(['container' => 'review-mr-42-app-1', 'tail' => '100', 'since' => '2026-12-15T09:00:00Z'], $query);
        self::assertContains('Authorization: Bearer '.$token, $call['options']['headers']);
    }

    public function testGatewayRejectionsArePassedOn(): void
    {
        FakeHttp::answer(static fn (): MockResponse => FakeHttp::json(['error' => 'Container not found'], 404));
        $this->client->request('GET', '/api/logs?container=traefik', server: ['HTTP_X_REVIEW_TOKEN' => $this->token()]);
        self::assertResponseStatusCodeSame(404);
        self::assertSame('Container not found', $this->json()['error']);
    }

    public function testLiveStreamIsPassedThrough(): void
    {
        $body = ['{"container":"review-mr-42-app-1","state":"running"}'."\n", '{"lines":[{"ts":"T","stream":"stdout","text":"live"}]}'."\n", '{"end":"time limit"}'."\n"];
        FakeHttp::answer(static fn (string $method, string $url): MockResponse => new MockResponse($body, ['response_headers' => ['content-type' => 'application/x-ndjson']]));

        $this->client->request('GET', '/api/logs/stream?container=review-mr-42-app-1&since=T0', server: ['HTTP_X_REVIEW_TOKEN' => $this->token()]);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/x-ndjson');
        self::assertSame(implode('', $body), $this->client->getInternalResponse()->getContent());
        self::assertStringStartsWith('http://gateway.test/logs/stream?', FakeHttp::$requests[0]['url']);
    }

    public function testLiveStreamErrorsAreJson(): void
    {
        FakeHttp::answer(static fn (): MockResponse => FakeHttp::json(['error' => 'Container not found'], 404));
        $this->client->request('GET', '/api/logs/stream?container=x', server: ['HTTP_X_REVIEW_TOKEN' => $this->token()]);
        self::assertResponseStatusCodeSame(404);
        self::assertSame('Container not found', $this->json()['error']);
    }

    public function testRenewKeepsTheCard(): void
    {
        $this->client->request('POST', '/api/logs/token', server: [
            'HTTP_X_REVIEW_TOKEN' => $this->token(30),
            'HTTP_X_AUTH_REQUEST_USER' => 'kay',
            'HTTP_ORIGIN' => 'https://'.self::HOST,
            'CONTENT_TYPE' => 'application/json',
        ], content: '{}');
        self::assertResponseIsSuccessful();

        $claims = FakeHttp::claims($this->json()['token']);
        self::assertSame(['type' => 'mr', 'project' => 'group/app', 'ref' => '42'], $claims['card']);
        self::assertSame('kay', $claims['sub']);
        self::assertSame(600, $claims['exp'] - $claims['iat']);
    }

    public function testRenewIsSameOriginOnlyAndNeedsAValidToken(): void
    {
        $this->client->request('POST', '/api/logs/token', server: ['HTTP_X_REVIEW_TOKEN' => $this->token(), 'HTTP_ORIGIN' => 'https://mr-42.example.org', 'CONTENT_TYPE' => 'application/json'], content: '{}');
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/api/logs/token', server: ['HTTP_X_REVIEW_TOKEN' => $this->token(-60), 'HTTP_ORIGIN' => 'https://'.self::HOST, 'CONTENT_TYPE' => 'application/json'], content: '{}');
        self::assertResponseStatusCodeSame(401);
    }
}
