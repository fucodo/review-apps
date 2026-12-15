<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Docker\Gateway;
use App\Docker\ReviewEnvironmentProvider;
use App\Security\TokenSigner;
use App\Tests\Support\FakeHttp;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ReviewEnvironmentProviderTest extends TestCase
{
    /** @var list<array<string, mixed>>|\Closure(): MockResponse */
    private array|\Closure $containers = [];
    private int $calls = 0;
    private ReviewEnvironmentProvider $provider;

    protected function setUp(): void
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            ++$this->calls;
            self::assertSame('GET', $method);
            self::assertSame('http://gateway.test/containers', $url);
            self::assertSame('list', FakeHttp::bearerClaims(['options' => $options])['scope']);

            return $this->containers instanceof \Closure ? ($this->containers)() : FakeHttp::json($this->containers);
        }, 'http://gateway.test');

        $this->provider = new ReviewEnvironmentProvider(
            new Gateway($http, new TokenSigner('unit-test-secret-0123456789abcdef0123456789')),
            new ArrayAdapter(),
            new NullLogger(),
        );
    }

    /**
     * @param array<string, string> $labels
     */
    public static function container(string $name, array $labels, string $state = 'running'): array
    {
        return [
            'Id' => hash('sha256', $name),
            'Names' => ['/'.$name],
            'Labels' => $labels + ['com.docker.compose.project' => preg_replace('/-[a-z]+-1$/', '', $name)],
            'State' => $state,
            'Status' => 'running' === $state ? 'Up 5 minutes' : 'Exited (0) 1 minute ago',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function mr(int $iid, string $project = 'group/app', string $variant = ''): array
    {
        return ['review.project' => $project, 'review.mr' => (string) $iid, 'review.variant' => $variant];
    }

    public function testGroupsVariantsAndServicesPerCard(): void
    {
        $this->containers = [
            self::container('review-mr-42-db-1', self::mr(42) + ['review.role' => 'service', 'review.service.name' => 'DB', 'review.service.order' => '90']),
            self::container('review-mr-42-app-1', self::mr(42) + ['review.role' => 'app', 'review.title' => 'Old', 'review.commit' => 'aaa', 'review.deployed_at' => '2026-12-01T10:00:00Z']),
            self::container('review-mr-42-mail-1', self::mr(42) + ['review.role' => 'service', 'review.service.name' => 'Mail', 'review.service.order' => '10', 'review.service.url' => 'https://mr-42/_mail/']),
            self::container('review-mr-42-demo-app-1', self::mr(42, variant: 'demo') + ['review.role' => 'app', 'review.title' => 'New', 'review.commit' => 'bbb', 'review.deployed_at' => '2026-12-02T10:00:00Z'], 'exited'),
            // Same IID in another project is another card
            self::container('other-mr-42-app-1', self::mr(42, 'other/app') + ['review.role' => 'app', 'review.title' => 'Other']),
        ];

        $data = $this->provider->fetch();
        self::assertTrue($data['ok']);
        self::assertSame([], $data['branches']);
        self::assertSame(['group/app', 'other/app'], array_column($data['environments'], 'project'));

        $card = $data['environments'][0];
        self::assertSame(42, $card['mr']);
        self::assertSame('New', $card['app']['title'], 'metadata of the most recently deployed variant');
        self::assertSame(['', 'demo'], array_column($card['variants'], 'name'), 'default variant first');
        self::assertSame('review-mr-42', $card['variants'][0]['stack']);
        self::assertSame('review-mr-42-app-1', $card['variants'][0]['app']['container']);
        self::assertSame(['Mail', 'DB'], array_column($card['variants'][0]['services'], 'name'), 'services by order');
        self::assertSame('review-mr-42-mail-1', $card['variants'][0]['services'][0]['container']);
        self::assertSame('exited', $card['variants'][1]['app']['state']);
    }

    public function testBranchDeploymentsAndIgnoredContainers(): void
    {
        $this->containers = [
            self::container('review-main-app-1', ['review.type' => 'branch', 'review.project' => 'group/app', 'review.branch' => 'main', 'review.mr' => '']),
            self::container('review-develop-app-1', ['review.type' => 'branch', 'review.project' => 'group/app', 'review.branch' => 'develop']),
            self::container('broken-branch-1', ['review.type' => 'branch', 'review.project' => 'group/app']),
            self::container('broken-mr-1', ['review.project' => 'group/app', 'review.mr' => '']),
        ];

        $data = $this->provider->fetch();
        self::assertSame(['develop', 'main'], array_column($data['branches'], 'branch'));
        self::assertSame([], $data['environments']);
        self::assertSame('', $data['branches'][1]['app']['mr_url'], 'no MR link for branch deployments');
    }

    public function testServesTheLastResultWhileTheGatewayIsDown(): void
    {
        $this->containers = [self::container('review-mr-1-app-1', self::mr(1))];
        $first = $this->provider->fetch();

        $this->containers = static fn (): MockResponse => new MockResponse('', ['error' => 'Connection refused']);
        $this->provider->invalidate();
        $data = $this->provider->fetch();

        self::assertFalse($data['ok']);
        self::assertSame('Docker API unreachable', $data['error']);
        self::assertSame($first['environments'], $data['environments']);
        self::assertSame($first['fetched_at'], $data['fetched_at']);
    }

    public function testCachesBetweenCalls(): void
    {
        $this->provider->fetch();
        $this->provider->fetch();
        self::assertSame(1, $this->calls);

        $this->provider->invalidate();
        $this->provider->fetch();
        self::assertSame(2, $this->calls);
    }

    public function testRefreshesWhenTheCacheIsOlderThanAnEvent(): void
    {
        $this->provider->fetch();
        usleep(600_000); // older than the minimum refresh interval
        $this->provider->fetch(microtime(true) - 0.1);
        self::assertSame(2, $this->calls, 'event newer than the cache');

        $this->provider->fetch(microtime(true) - 0.1);
        self::assertSame(2, $this->calls, 'at most one refresh per half second');

        $this->provider->fetch(microtime(true) - 3600);
        self::assertSame(2, $this->calls, 'event older than the cache');

        usleep(600_000);
        $this->provider->fetch(microtime(true) + 3600);
        self::assertSame(2, $this->calls, 'events from the future are ignored');
    }
}
