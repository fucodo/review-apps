<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dashboard\Logo;
use App\Docker\Card;
use App\Docker\Gateway;
use App\Docker\ReviewEnvironmentProvider;
use App\Security\AccessPolicy;
use App\Security\InvalidTokenException;
use App\Security\TokenSigner;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Container logs of one card, like `docker logs -t`.
 *
 * The page gets a short-lived "logs" token for its card. The API endpoints only accept this
 * token (header X-Review-Token) and pass it on to the gateway, which checks it again and only
 * serves containers of that card. The page renews the token before it expires.
 *
 * "Follow" streams new lines live (/api/logs/stream, passed through from the gateway). Every open
 * stream occupies one PHP thread in the dashboard and one in the gateway (FrankenPHP max_threads).
 */
final class LogsController extends AbstractController
{
    public const int TOKEN_TTL = 600;
    private const string TOKEN_HEADER = 'X-Review-Token';

    public function __construct(
        private readonly TokenSigner $tokens,
        private readonly AccessPolicy $access,
        private readonly Gateway $gateway,
        private readonly ReviewEnvironmentProvider $provider,
    ) {
    }

    #[Route('/logs', name: 'logs', methods: ['GET', 'HEAD'])]
    public function page(Request $request, Logo $logo): Response
    {
        $card = Card::fromQuery($request);
        if (null === $card) {
            throw $this->createNotFoundException('Expected ?project=…&mr=… or ?project=…&branch=…');
        }

        $response = $this->render('logs.html.twig', [
            'logo' => $logo,
            'card' => $card,
            'token' => $this->tokens->sign('logs', $card, $this->access->user(), self::TOKEN_TTL),
        ]);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /** Exchanges a still valid logs token for a fresh one (same card). */
    #[Route('/api/logs/token', name: 'api_logs_token', methods: ['POST'])]
    public function renew(Request $request): JsonResponse
    {
        if (!$this->access->isSameOrigin($request)) {
            return new JsonResponse(['error' => 'Cross-origin request rejected'], Response::HTTP_FORBIDDEN);
        }
        $card = $this->card($request);
        if ($card instanceof JsonResponse) {
            return $card;
        }

        return $this->noStore(new JsonResponse([
            'token' => $this->tokens->sign('logs', $card, $this->access->user(), self::TOKEN_TTL),
            'expires_in' => self::TOKEN_TTL,
        ]));
    }

    /** Containers of the card, grouped by variant. */
    #[Route('/api/logs/containers', name: 'api_logs_containers', methods: ['GET'])]
    public function containers(Request $request): JsonResponse
    {
        $card = $this->card($request);
        if ($card instanceof JsonResponse) {
            return $card;
        }

        $data = $this->provider->fetch();
        $containers = [];
        foreach ([...$data['branches'], ...$data['environments']] as $env) {
            if (!$card->matches($env)) {
                continue;
            }
            foreach ($env['variants'] as $variant) {
                $app = $variant['app'] ? [['name' => 'App', ...$variant['app']]] : [];
                foreach ([...$app, ...$variant['services']] as $c) {
                    if ('' === ($c['container'] ?? '')) {
                        continue;
                    }
                    $containers[] = [
                        'variant' => $variant['name'],
                        'name' => $c['name'],
                        'container' => $c['container'],
                        'state' => $c['state'],
                        'status' => $c['status'],
                    ];
                }
            }
        }

        return $this->noStore(new JsonResponse(['card' => $card->toArray(), 'containers' => $containers]));
    }

    /** ?container=<name>&tail=500&since=<timestamp of the last line> */
    #[Route('/api/logs', name: 'api_logs', methods: ['GET'])]
    public function logs(Request $request): JsonResponse
    {
        $card = $this->card($request);
        if ($card instanceof JsonResponse) {
            return $card;
        }

        $since = $request->query->getString('since');
        $result = $this->gateway->logs(
            (string) $request->headers->get(self::TOKEN_HEADER),
            $request->query->getString('container'),
            $request->query->getInt('tail', 500),
            '' !== $since ? $since : null,
        );

        return $this->noStore(new JsonResponse($result['data'], $result['status']));
    }

    /**
     * Live log lines as NDJSON, see handle_logs_stream() in gateway/gateway.php.
     * ?container=<name>&since=<timestamp of the last line already shown>
     */
    #[Route('/api/logs/stream', name: 'api_logs_stream', methods: ['GET'])]
    public function liveLogs(Request $request): Response
    {
        $card = $this->card($request);
        if ($card instanceof JsonResponse) {
            return $card;
        }

        $since = $request->query->getString('since');
        try {
            $upstream = $this->gateway->logStream(
                (string) $request->headers->get(self::TOKEN_HEADER),
                $request->query->getString('container'),
                '' !== $since ? $since : null,
            );
            $status = $upstream->getStatusCode();
            if (200 !== $status) {
                return $this->noStore(new JsonResponse($upstream->toArray(false), $status));
            }
        } catch (ExceptionInterface $e) {
            return $this->noStore(new JsonResponse(['error' => 'Docker gateway unreachable ('.$e->getMessage().')'], Response::HTTP_BAD_GATEWAY));
        }

        return new StreamedResponse(function () use ($upstream): void {
            set_time_limit(0);
            try {
                foreach ($this->gateway->chunks($upstream) as $chunk) {
                    echo $chunk;
                    flush();
                    // The browser went away: stop reading, which closes the gateway's stream
                    if (connection_aborted()) {
                        break;
                    }
                }
            } catch (ExceptionInterface) {
                echo json_encode(['end' => 'Docker gateway connection lost']), "\n";
            } finally {
                $upstream->cancel();
            }
        }, Response::HTTP_OK, [
            'Content-Type' => 'application/x-ndjson',
            'Cache-Control' => 'no-store',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /** The card of the request's logs token, or an error response. */
    private function card(Request $request): Card|JsonResponse
    {
        try {
            $claims = $this->tokens->verify((string) $request->headers->get(self::TOKEN_HEADER), 'logs');
        } catch (InvalidTokenException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_UNAUTHORIZED);
        }

        return Card::fromArray(\is_array($claims['card'] ?? null) ? $claims['card'] : [])
            ?? new JsonResponse(['error' => 'Token without card'], Response::HTTP_UNAUTHORIZED);
    }

    private function noStore(JsonResponse $response): JsonResponse
    {
        $response->headers->set('Cache-Control', 'no-store');
        $response->setEncodingOptions(\JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE);

        return $response;
    }
}
