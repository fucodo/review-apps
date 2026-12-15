<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\FakeHttp;
use App\Tests\Unit\ReviewEnvironmentProviderTest;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\Response\MockResponse;

final class EnvironmentsApiTest extends WebTestCase
{
    private const string HOST = 'reviews.example.org';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        FakeHttp::reset();
        self::setAdmins('');
        $this->client = static::createClient([], ['HTTP_HOST' => self::HOST, 'HTTPS' => 'on']);
        FakeHttp::answer(static fn (string $method, string $url): MockResponse => match ("$method $url") {
            'GET http://gateway.test/containers' => FakeHttp::json([
                ReviewEnvironmentProviderTest::container('review-mr-42-app-1', ReviewEnvironmentProviderTest::mr(42) + ['review.role' => 'app', 'review.title' => 'Test']),
            ]),
            default => throw new \LogicException("Unexpected request $method $url"),
        });
    }

    protected function tearDown(): void
    {
        self::setAdmins('');
        FakeHttp::reset();
        parent::tearDown();
    }

    private static function setAdmins(string $admins): void
    {
        $_ENV['DASHBOARD_ADMINS'] = $_SERVER['DASHBOARD_ADMINS'] = $admins;
    }

    private function control(string $action, array $body, array $headers = []): array
    {
        $this->client->request('POST', "/api/environments/$action", server: $headers + [
            'HTTP_ORIGIN' => 'https://'.self::HOST,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode($body));

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    private function gatewayCalls(string $path): array
    {
        return array_values(array_filter(FakeHttp::$requests, static fn (array $r): bool => str_ends_with($r['url'], $path)));
    }

    public function testDashboardPageLoadsTheComponent(): void
    {
        $crawler = $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        $component = $crawler->filterXPath('//review-environments');
        self::assertSame('/api/environments', $component->attr('src'));
        self::assertSame('/logs', $component->attr('logs'));
        self::assertSame('/.well-known/mercure', $component->attr('hub'));
    }

    public function testListIncludesTheViewer(): void
    {
        $this->client->request('GET', '/api/environments', server: ['HTTP_X_AUTH_REQUEST_USER' => 'kay']);
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);

        self::assertSame(['user' => 'kay', 'can_control' => true], $data['viewer']);
        self::assertSame('review-mr-42-app-1', $data['environments'][0]['app']['container']);
        self::assertNotEmpty($this->client->getResponse()->getEtag());
    }

    public function testStopIsForwardedWithAScopedToken(): void
    {
        FakeHttp::answer(static fn (string $method, string $url): MockResponse => FakeHttp::json(['ok' => true, 'containers' => [['container' => 'review-mr-42-app-1', 'result' => 'stopped']]]));

        $data = $this->control('stop', ['project' => 'group/app', 'mr' => 42], ['HTTP_X_AUTH_REQUEST_USER' => 'kay']);
        self::assertResponseIsSuccessful();
        self::assertTrue($data['ok']);

        [$call] = $this->gatewayCalls('/stop');
        self::assertSame('POST', $call['method']);
        $claims = FakeHttp::bearerClaims($call);
        self::assertSame('stop', $claims['scope']);
        self::assertSame('kay', $claims['sub']);
        self::assertSame(['type' => 'mr', 'project' => 'group/app', 'ref' => '42'], $claims['card']);
        self::assertLessThanOrEqual(30, $claims['exp'] - $claims['iat']);
    }

    public function testStartOfABranchDeployment(): void
    {
        FakeHttp::answer(static fn (): MockResponse => FakeHttp::json(['ok' => true, 'containers' => []]));
        $this->control('start', ['project' => 'group/app', 'branch' => 'main']);
        self::assertResponseIsSuccessful();
        self::assertSame(['type' => 'branch', 'project' => 'group/app', 'ref' => 'main'], FakeHttp::bearerClaims($this->gatewayCalls('/start')[0])['card']);
    }

    public function testGatewayErrorsArePassedOn(): void
    {
        FakeHttp::answer(static fn (): MockResponse => FakeHttp::json(['error' => 'No containers found for group/app !99'], 404));
        $data = $this->control('stop', ['project' => 'group/app', 'mr' => 99]);
        self::assertResponseStatusCodeSame(404);
        self::assertSame('No containers found for group/app !99', $data['error']);
    }

    public function testCrossOriginRequestsAreRejected(): void
    {
        $this->control('stop', ['project' => 'group/app', 'mr' => 42], ['HTTP_ORIGIN' => 'https://mr-42.example.org']);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/api/environments/stop', ['project' => 'group/app', 'mr' => 42], server: ['HTTP_ORIGIN' => 'https://'.self::HOST]);
        self::assertResponseStatusCodeSame(403, 'form posts are rejected');

        self::assertSame([], $this->gatewayCalls('/stop'));
    }

    public function testOnlyAdminsMayControlWhenAdminsAreSet(): void
    {
        self::setAdmins('kay, ops@example.org');

        $this->client->request('GET', '/api/environments', server: ['HTTP_X_AUTH_REQUEST_USER' => 'bob']);
        self::assertFalse(json_decode((string) $this->client->getResponse()->getContent(), true)['viewer']['can_control']);

        $data = $this->control('stop', ['project' => 'group/app', 'mr' => 42], ['HTTP_X_AUTH_REQUEST_USER' => 'bob']);
        self::assertResponseStatusCodeSame(403);
        self::assertStringContainsString('admins', $data['error']);
        self::assertSame([], $this->gatewayCalls('/stop'));

        FakeHttp::answer(static fn (): MockResponse => FakeHttp::json(['ok' => true, 'containers' => []]));
        $this->control('stop', ['project' => 'group/app', 'mr' => 42], ['HTTP_X_AUTH_REQUEST_EMAIL' => 'Ops@Example.org']);
        self::assertResponseIsSuccessful();
    }

    public function testInvalidCardsAreRejected(): void
    {
        $this->control('stop', ['project' => 'group/app']);
        self::assertResponseStatusCodeSame(400);
        $this->control('stop', ['project' => 'group/app', 'mr' => 'x']);
        self::assertResponseStatusCodeSame(400);
        self::assertSame([], $this->gatewayCalls('/stop'));
    }

    public function testOnlyStopAndStartExist(): void
    {
        $this->control('remove', ['project' => 'group/app', 'mr' => 42]);
        self::assertResponseStatusCodeSame(404);
    }
}
