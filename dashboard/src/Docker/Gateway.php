<?php

declare(strict_types=1);

namespace App\Docker;

use App\Security\TokenSigner;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Client of the Docker gateway (gateway/gateway.php), the only service with Docker socket access.
 * Every request carries a short-lived token scoped to the action and card.
 */
final class Gateway
{
    private const int INTERNAL_TTL = 30;

    public function __construct(
        #[Target('gateway.client')] private readonly HttpClientInterface $client,
        private readonly TokenSigner $tokens,
    ) {
    }

    /**
     * @return list<array<string, mixed>> all review containers
     *
     * @throws ExceptionInterface|\JsonException
     */
    public function containers(): array
    {
        $response = $this->client->request('GET', '/containers', [
            'auth_bearer' => $this->tokens->sign('list', null, null, self::INTERNAL_TTL),
        ]);

        return json_decode($response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param string $token a "logs" token of the browser, passed on as is
     *
     * @return array{status: int, data: array<string, mixed>}
     */
    public function logs(string $token, string $container, int $tail, ?string $since): array
    {
        return $this->call('GET', '/logs', $token, [
            'query' => array_filter(['container' => $container, 'tail' => $tail, 'since' => $since]),
            'timeout' => 10,
            'max_duration' => 30,
        ]);
    }

    /**
     * Opens the gateway's live log stream (NDJSON). The caller passes it on chunk by chunk.
     * The gateway sends a keep-alive line every 15 s and ends the stream after 5 minutes at most.
     *
     * @param string $token a "logs" token of the browser, passed on as is
     */
    public function logStream(string $token, string $container, ?string $since): ResponseInterface
    {
        return $this->client->request('GET', '/logs/stream', [
            'auth_bearer' => $token,
            'query' => array_filter(['container' => $container, 'since' => $since]),
            'timeout' => 40,
            'max_duration' => 330,
            'buffer' => false,
        ]);
    }

    /**
     * Opens the gateway's stream of review container events (NDJSON), see handle_events() in
     * gateway/gateway.php. It ends after 5 minutes at most, the caller reconnects.
     */
    public function eventStream(): ResponseInterface
    {
        return $this->client->request('GET', '/events', [
            'auth_bearer' => $this->tokens->sign('events', null, null, 330),
            'timeout' => 40,
            'max_duration' => 340,
            'buffer' => false,
        ]);
    }

    /**
     * The body of a logStream() or eventStream() response as it arrives.
     *
     * @return \Generator<string>
     *
     * @throws ExceptionInterface
     */
    public function chunks(ResponseInterface $response): \Generator
    {
        foreach ($this->client->stream($response) as $chunk) {
            if (!$chunk->isTimeout()) {
                yield $chunk->getContent();
            }
        }
    }

    /**
     * @param 'stop'|'start' $action
     *
     * @return array{status: int, data: array<string, mixed>}
     */
    public function control(string $action, Card $card, ?string $user): array
    {
        return $this->call('POST', '/'.$action, $this->tokens->sign($action, $card, $user, self::INTERNAL_TTL), [
            'timeout' => 60,
            'max_duration' => 60,
        ]);
    }

    /**
     * @return array{status: int, data: array<string, mixed>}
     */
    private function call(string $method, string $path, string $token, array $options): array
    {
        try {
            $response = $this->client->request($method, $path, ['auth_bearer' => $token] + $options);

            return ['status' => $response->getStatusCode(), 'data' => $response->toArray(false)];
        } catch (ExceptionInterface $e) {
            return ['status' => 502, 'data' => ['error' => 'Docker gateway unreachable ('.$e->getMessage().')']];
        }
    }
}
