<?php

declare(strict_types=1);

/**
 * Docker gateway – the only component with access to the Docker socket.
 *
 * Every request needs a short-lived HS256 token (JWT) issued by the dashboard, scoped to one
 * action and, except for the listing, to one card (project + MR or project + branch):
 *
 *   GET  /containers            scope "list"   all review containers (slimmed down)
 *   GET  /logs?container=NAME   scope "logs"   logs of one container of the card (like `docker logs -t`)
 *   GET  /logs/stream?…         scope "logs"   new log lines as they arrive (like `docker logs -f`), NDJSON
 *   GET  /events                scope "events" container events of review containers (like `docker events`), NDJSON
 *   POST /stop                  scope "stop"   stops all containers of the card
 *   POST /start                 scope "start"  starts all containers of the card (services first)
 *   GET  /health                no token
 *
 * Independently of the token, the gateway only ever touches containers carrying the review labels
 * of the card, so neither the dashboard nor a token can reach Traefik or any other container.
 */

require dirname(__DIR__).'/gateway.php';

try {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', \PHP_URL_PATH);

    if ('/health' === $path) {
        respond(200, ['ok' => true]);
    }

    match ([$method, $path]) {
        ['GET', '/containers'] => (static function (): never {
            verify_token(bearer_token(), 'list');
            $containers = [];
            // Docker ANDs label filters, so MR and branch containers need one request each
            foreach (['review.mr', 'review.type=branch'] as $filter) {
                foreach (list_containers([$filter]) as $c) {
                    $containers[$c['Id']] = slim($c);
                }
            }
            respond(200, array_values($containers));
        })(),
        ['GET', '/logs'] => handle_logs(verify_token(bearer_token(), 'logs')),
        ['GET', '/logs/stream'] => handle_logs_stream(verify_token(bearer_token(), 'logs')),
        ['GET', '/events'] => handle_events(verify_token(bearer_token(), 'events')),
        ['POST', '/stop'] => handle_control('stop', verify_token(bearer_token(), 'stop')),
        ['POST', '/start'] => handle_control('start', verify_token(bearer_token(), 'start')),
        default => throw new HttpError('Not found', 404),
    };
} catch (HttpError $e) {
    respond($e->getCode() ?: 500, ['error' => $e->getMessage()]);
} catch (Throwable $e) {
    audit('Internal error: '.$e->getMessage());
    respond(500, ['error' => 'Internal gateway error']);
}
