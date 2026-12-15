<?php

declare(strict_types=1);

namespace App\Controller;

use App\Docker\Card;
use App\Docker\Gateway;
use App\Docker\ReviewEnvironmentProvider;
use App\Security\AccessPolicy;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class ApiController
{
    public function __construct(
        private readonly ReviewEnvironmentProvider $provider,
        private readonly AccessPolicy $access,
        private readonly Gateway $gateway,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/api/environments', name: 'api_environments', methods: ['GET', 'HEAD'])]
    public function environments(Request $request): Response
    {
        // ?after=<unix time> after a live update: data must not be older than the event
        $after = $request->query->get('after');
        $data = $this->provider->fetch(is_numeric($after) ? (float) $after : null);

        // Optional filter on the GitLab project path, e.g. ?project=group/app
        $project = $request->query->getString('project');
        if ('' !== $project) {
            foreach (['branches', 'environments'] as $list) {
                $data[$list] = array_values(array_filter(
                    $data[$list],
                    static fn (array $env): bool => $env['project'] === $project,
                ));
            }
        }

        // What the current user may do, so the page only offers allowed actions
        $data['viewer'] = ['user' => $this->access->user(), 'can_control' => $this->access->canControl()];

        $response = new JsonResponse($data);
        $response->setEncodingOptions(\JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);

        // Polling clients revalidate via ETag and get a body-less 304 while nothing changed
        $response->setEtag(hash('xxh128', $response->getContent()));
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-cache');
        $response->isNotModified($request);

        return $response;
    }

    /**
     * Stops or starts all containers of a card (every variant).
     * Body: {"project": "group/app", "mr": 42} or {"project": "group/app", "branch": "main"}
     */
    #[Route('/api/environments/{action}', name: 'api_environments_control', requirements: ['action' => 'stop|start'], methods: ['POST'])]
    public function control(string $action, Request $request): JsonResponse
    {
        if (!$this->access->isSameOrigin($request)) {
            return new JsonResponse(['error' => 'Cross-origin request rejected'], Response::HTTP_FORBIDDEN);
        }
        if (!$this->access->canControl()) {
            return new JsonResponse(['error' => 'Only dashboard admins may stop or start environments'], Response::HTTP_FORBIDDEN);
        }

        try {
            $body = $request->toArray();
        } catch (\Throwable) {
            $body = [];
        }
        $card = Card::fromArray($body);
        if (null === $card) {
            return new JsonResponse(['error' => 'Expected {"project": …, "mr": …} or {"project": …, "branch": …}'], Response::HTTP_BAD_REQUEST);
        }

        $user = $this->access->user();
        $result = $this->gateway->control($action, $card, $user);
        $this->provider->invalidate();
        $this->logger->notice('{action} {card} by {user}: HTTP {status}', [
            'action' => $action, 'card' => $card->label(), 'user' => $user ?? 'anonymous', 'status' => $result['status'],
        ]);

        return new JsonResponse($result['data'], $result['status']);
    }
}
