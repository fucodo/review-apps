<?php

declare(strict_types=1);

namespace App\Docker;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/**
 * Reads review containers via the Docker gateway and groups them into
 *  - merge request environments (per project and MR IID) and
 *  - protected branch deployments (review.type=branch, per project and branch).
 *
 * Results are cached for a few seconds, so any number of open dashboards cause at most one
 * round of Docker API calls per TTL. After a live update (Docker event) pages ask for data not
 * older than the event, which refreshes the cache once for all of them. If the API is unreachable, the last successful result is
 * served with ok=false, so clients keep showing data instead of an empty list.
 */
final class ReviewEnvironmentProvider
{
    private const string CACHE_KEY = 'environments';
    private const string LAST_GOOD_KEY = 'environments.last_good';
    private const int TTL = 5;
    private const float MIN_REFRESH_INTERVAL = 0.5;

    public function __construct(
        private readonly Gateway $gateway,
        #[Target('review.cache')] private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{ok: bool, error: ?string, fetched_at: ?string, branches: list<array<string, mixed>>, environments: list<array<string, mixed>>}
     */
    public function fetch(?float $notBefore = null): array
    {
        // Refresh if the cached data is older than the event. At most every half second, so
        // clients can't force a Docker round trip on every request.
        if (null !== $notBefore && $notBefore <= microtime(true) + 1) {
            $fetchedAt = $this->fetchedAt();
            if ($notBefore > $fetchedAt && microtime(true) - $fetchedAt >= self::MIN_REFRESH_INTERVAL) {
                $this->invalidate();
            }
        }

        return $this->cache->get(self::CACHE_KEY, function (ItemInterface $item): array {
            $item->expiresAfter(self::TTL);

            try {
                $result = [
                    'ok' => true,
                    'error' => null,
                    'fetched_at' => \DateTimeImmutable::createFromFormat('U.u', \sprintf('%.6F', microtime(true)))->format('Y-m-d\TH:i:s.vP'),
                    ...$this->group($this->gateway->containers()),
                ];
            } catch (ExceptionInterface|\JsonException $e) {
                $this->logger->error('Docker gateway request failed: {message}', ['message' => $e->getMessage(), 'exception' => $e]);
                $last = $this->cache->get(self::LAST_GOOD_KEY, static fn (): ?array => null);

                return [
                    'ok' => false,
                    'error' => 'Docker API unreachable',
                    'fetched_at' => $last['fetched_at'] ?? null,
                    'branches' => $last['branches'] ?? [],
                    'environments' => $last['environments'] ?? [],
                ];
            }

            // beta=INF forces the value to be recomputed and stored
            $this->cache->get(self::LAST_GOOD_KEY, static fn (): array => $result, \INF);

            return $result;
        });
    }

    /** Unix time (with microseconds) of the cached listing, 0 if there is none. */
    private function fetchedAt(): float
    {
        $cached = $this->cache->get(self::CACHE_KEY, static fn (ItemInterface $item): ?array => null, 0);
        if (null === $cached) {
            $this->invalidate(); // don't keep the placeholder

            return 0.0;
        }
        $at = \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.vP', (string) $cached['fetched_at']);

        return false === $at ? 0.0 : (float) $at->format('U.u');
    }

    /** Drops the cached listing, e.g. after an environment was stopped or started. */
    public function invalidate(): void
    {
        $this->cache->delete(self::CACHE_KEY);
    }

    /**
     * Groups all containers of one environment (project + MR, or project + branch). An environment
     * can be deployed in several variants (review.variant, same image for different use cases),
     * each with its own app and sub-services. Within a variant, the app carries the metadata and
     * every other container with review.role=service becomes a sub-service (link and/or status).
     *
     * @param list<array<string, mixed>> $containers
     *
     * @return array{branches: list<array<string, mixed>>, environments: list<array<string, mixed>>}
     */
    private function group(array $containers): array
    {
        $branches = [];
        $mrs = [];
        foreach ($containers as $c) {
            $l = $c['Labels'] ?? [];
            $project = $l['review.project'] ?? '';
            $variant = trim($l['review.variant'] ?? '');

            if ('branch' === ($l['review.type'] ?? 'mr')) {
                $branch = $l['review.branch'] ?? '';
                if ('' === $branch) {
                    continue;
                }
                $group = &$branches[$project."\0".$branch];
                $group ??= ['project' => $project, 'branch' => $branch, 'app' => null, 'variants' => []];
            } else {
                $mr = (int) ($l['review.mr'] ?? 0);
                if (0 === $mr) {
                    continue;
                }
                // MR IIDs are only unique per project
                $group = &$mrs[$project."\0".$mr];
                $group ??= ['project' => $project, 'mr' => $mr, 'app' => null, 'variants' => []];
            }
            $group['variants'][$variant] ??= ['name' => $variant, 'stack' => $l['com.docker.compose.project'] ?? '', 'app' => null, 'services' => []];
            $container = ltrim($c['Names'][0] ?? '', '/');

            if ('app' === ($l['review.role'] ?? 'app')) {
                $group['variants'][$variant]['app'] = [
                    'title' => $l['review.title'] ?? '',
                    'branch' => $l['review.branch'] ?? '',
                    'branch_url' => $l['review.branch_url'] ?? '',
                    'commit' => $l['review.commit'] ?? '',
                    'author' => $l['review.author'] ?? '',
                    'url' => $l['review.url'] ?? '',
                    'mr_url' => isset($group['mr']) ? ($l['review.mr_url'] ?? '') : '',
                    'deployed_at' => $l['review.deployed_at'] ?? '',
                    'state' => $c['State'] ?? 'unknown',
                    'status' => $c['Status'] ?? '',
                    'container' => $container,
                ];
            } else {
                $group['variants'][$variant]['services'][] = [
                    'name' => $l['review.service.name'] ?? ($l['com.docker.compose.service'] ?? '?'),
                    'url' => $l['review.service.url'] ?? '',
                    'order' => (int) ($l['review.service.order'] ?? 100),
                    'state' => $c['State'] ?? 'unknown',
                    'status' => $c['Status'] ?? '',
                    'container' => $container,
                ];
            }
            unset($group);
        }

        $branches = array_map(self::finish(...), array_values($branches));
        usort($branches, static fn (array $a, array $b): int => [$a['project'], $a['branch']] <=> [$b['project'], $b['branch']]);

        $mrs = array_map(self::finish(...), array_values($mrs));
        usort($mrs, static fn (array $a, array $b): int => [$a['project'], $b['mr']] <=> [$b['project'], $a['mr']]);

        return ['branches' => $branches, 'environments' => $mrs];
    }

    /**
     * Sorts variants (default variant "" first) and their services, and takes the environment
     * metadata (title, commit, …) from the most recently deployed variant.
     *
     * @param array<string, mixed> $group
     *
     * @return array<string, mixed>
     */
    private static function finish(array $group): array
    {
        $variants = array_values($group['variants']);
        usort($variants, static fn (array $a, array $b): int => [$a['name'] !== '', $a['name']] <=> [$b['name'] !== '', $b['name']]);
        foreach ($variants as &$v) {
            usort($v['services'], static fn (array $a, array $b): int => [$a['order'], $a['name']] <=> [$b['order'], $b['name']]);
        }
        unset($v);

        $apps = array_filter(array_column($variants, 'app'));
        usort($apps, static fn (array $a, array $b): int => strcmp($b['deployed_at'], $a['deployed_at']));

        $group['app'] = $apps[0] ?? null;
        $group['variants'] = $variants;

        return $group;
    }
}
