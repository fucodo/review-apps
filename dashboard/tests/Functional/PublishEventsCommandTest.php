<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\FakeHttp;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\Response\MockResponse;

final class PublishEventsCommandTest extends KernelTestCase
{
    protected function setUp(): void
    {
        FakeHttp::reset();
    }

    protected function tearDown(): void
    {
        FakeHttp::reset();
        parent::tearDown();
    }

    private function publishEvents(MockResponse $events): CommandTester
    {
        FakeHttp::answer(static fn (string $method, string $url): MockResponse => match ("$method $url") {
            'GET http://gateway.test/events' => $events,
            'POST http://hub.test/.well-known/mercure' => new MockResponse('urn:uuid:1'),
            default => throw new \LogicException("Unexpected request $method $url"),
        });

        $tester = new CommandTester((new Application(self::bootKernel()))->find('app:publish-events'));
        $tester->execute(['--once' => true]);

        return $tester;
    }

    /**
     * @return list<array{token: array, body: array}>
     */
    private static function published(): array
    {
        $updates = [];
        foreach (FakeHttp::$requests as $request) {
            if ('POST' === $request['method']) {
                parse_str((string) $request['options']['body'], $body);
                $updates[] = ['token' => FakeHttp::bearerClaims($request), 'body' => $body];
            }
        }

        return $updates;
    }

    public function testPublishesAResyncAndEveryEvent(): void
    {
        $event = ['action' => 'die', 'container' => 'review-mr-42-app-1', 'card' => ['type' => 'mr', 'project' => 'group/app', 'ref' => '42'], 'time' => 1797358279168677529];
        $tester = $this->publishEvents(new MockResponse([
            '{"ready":true}'."\n",
            '{"ping":true}'."\n".'{"event":'.json_encode($event),   // split across chunks
            "}\n",
            '{"end":"time limit"}'."\n",
        ]));

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame('events', FakeHttp::bearerClaims(FakeHttp::$requests[0])['scope']);

        $updates = self::published();
        self::assertCount(2, $updates);
        self::assertSame('environments', $updates[0]['body']['topic']);
        self::assertSame('resync', json_decode($updates[0]['body']['data'], true)['type']);
        self::assertSame(['type' => 'container'] + $event, json_decode($updates[1]['body']['data'], true));
    }

    public function testPublisherTokenMatchesWhatTheHubExpects(): void
    {
        $this->publishEvents(new MockResponse(['{"ready":true}'."\n", '{"end":"time limit"}'."\n"]));

        $request = array_values(array_filter(FakeHttp::$requests, static fn (array $r): bool => 'POST' === $r['method']))[0];
        $header = implode("\n", $request['options']['headers']);
        preg_match('/^Authorization: Bearer (\S+)$/mi', $header, $m);

        // Format of `frankenphp mercure-token` (RFC 9068 + RFC 9396), see PublishEventsCommand
        self::assertSame(['alg' => 'HS256', 'typ' => 'at+jwt'], FakeHttp::claims($m[1], 0));
        $claims = FakeHttp::claims($m[1]);
        self::assertSame('review-events', $claims['iss']);
        self::assertSame('http://hub.test/.well-known/mercure', $claims['aud']);
        self::assertSame([[
            'type' => 'https://mercure.rocks/authorization-detail',
            'actions' => ['publish'],
            'topics' => [['match' => 'environments']],
        ]], $claims['authorization_details']);
        self::assertLessThanOrEqual(60, $claims['exp'] - $claims['iat']);
        self::assertMatchesRegularExpression('/^urn:uuid:[0-9a-f-]{36}$/', $claims['jti']);

        $signature = rtrim(strtr(base64_encode(hash_hmac('sha256', strstr($m[1], '.', true).'.'.explode('.', $m[1])[1], $_SERVER['MERCURE_PUBLISHER_JWT_KEY'], true)), '+/', '-_'), '=');
        self::assertSame($signature, explode('.', $m[1])[2]);
    }

    public function testGatewayErrorsFail(): void
    {
        $tester = $this->publishEvents(FakeHttp::json(['error' => 'Invalid token'], 401));
        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('401', $tester->getDisplay());
        self::assertSame([], self::published());
    }

    public function testUnexpectedEndOfTheStreamFails(): void
    {
        $tester = $this->publishEvents(new MockResponse(['{"ready":true}'."\n", '{"end":"Docker API: connection refused"}'."\n"]));
        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('connection refused', $tester->getDisplay());
    }
}
