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

const SOCKET = '/var/run/docker.sock';
const ISSUER = 'review-dashboard';
const AUDIENCE = 'review-gateway';
const MAX_TOKEN_LIFETIME = 3600;
const CLOCK_LEEWAY = 5;
const DEFAULT_TAIL = 500;
const MAX_TAIL = 5000;
const MAX_LOG_BYTES = 8 << 20;
const STOP_TIMEOUT = 10;
// A live stream ends after this many seconds (or when its token expires), the client reconnects
const STREAM_MAX_SECONDS = 300;
const STREAM_PING_SECONDS = 15;

final class HttpError extends RuntimeException
{
}

function respond(int $status, array $data): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($data, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function audit(string $message): void
{
    file_put_contents('php://stderr', sprintf("[%s] %s\n", gmdate('Y-m-d\TH:i:s\Z'), $message));
}

// --- Tokens --------------------------------------------------------------------------------

function b64url_decode(string $data): string
{
    $decoded = base64_decode(strtr($data, '-_', '+/').str_repeat('=', (4 - \strlen($data) % 4) % 4), true);
    if (false === $decoded) {
        throw new HttpError('Invalid token', 401);
    }

    return $decoded;
}

/**
 * @return array<string, mixed> the verified claims
 */
function verify_token(string $jwt, string $scope): array
{
    $secret = (string) ($_SERVER['GATEWAY_SECRET'] ?? getenv('GATEWAY_SECRET'));
    if (\strlen($secret) < 32) {
        throw new HttpError('Gateway not configured (GATEWAY_SECRET missing or too short)', 500);
    }

    $parts = explode('.', $jwt);
    if (3 !== \count($parts)) {
        throw new HttpError('Invalid token', 401);
    }
    [$head, $payload, $signature] = $parts;

    if (!hash_equals(hash_hmac('sha256', $head.'.'.$payload, $secret, true), b64url_decode($signature))) {
        throw new HttpError('Invalid token', 401);
    }
    $header = json_decode(b64url_decode($head), true);
    $claims = json_decode(b64url_decode($payload), true);
    if (!\is_array($header) || 'HS256' !== ($header['alg'] ?? null) || !\is_array($claims)) {
        throw new HttpError('Invalid token', 401);
    }

    $now = time();
    $iat = $claims['iat'] ?? null;
    $exp = $claims['exp'] ?? null;
    if (ISSUER !== ($claims['iss'] ?? null) || AUDIENCE !== ($claims['aud'] ?? null)
        || !\is_int($iat) || !\is_int($exp) || $iat > $now + CLOCK_LEEWAY || $exp - $iat > MAX_TOKEN_LIFETIME) {
        throw new HttpError('Invalid token', 401);
    }
    if ($exp < $now - CLOCK_LEEWAY) {
        throw new HttpError('Token expired', 401);
    }
    if (($claims['scope'] ?? null) !== $scope) {
        throw new HttpError('Token not valid for this action', 403);
    }

    return $claims;
}

/**
 * @return array{type: string, project: string, ref: string}
 */
function card_from_claims(array $claims): array
{
    $card = $claims['card'] ?? null;
    if (!\is_array($card) || !\in_array($card['type'] ?? null, ['mr', 'branch'], true)
        || !\is_string($card['project'] ?? null) || !\is_string($card['ref'] ?? null) || '' === $card['ref']) {
        throw new HttpError('Token without valid card', 403);
    }
    if ('mr' === $card['type'] && !preg_match('/^[1-9][0-9]*$/', $card['ref'])) {
        throw new HttpError('Token without valid card', 403);
    }

    return $card;
}

function card_label(array $card): string
{
    return sprintf('%s %s%s', '' !== $card['project'] ? $card['project'] : '(no project)', 'mr' === $card['type'] ? '!' : '', $card['ref']);
}

/** Same grouping rules as the dashboard (ReviewEnvironmentProvider::group). */
function card_matches(array $labels, array $card): bool
{
    $type = 'branch' === ($labels['review.type'] ?? 'mr') ? 'branch' : 'mr';
    if ($type !== $card['type'] || ($labels['review.project'] ?? '') !== $card['project']) {
        return false;
    }

    return 'branch' === $type
        ? ($labels['review.branch'] ?? '') === $card['ref']
        : (int) ($labels['review.mr'] ?? 0) === (int) $card['ref'];
}

// --- Docker API --------------------------------------------------------------------------

/**
 * @param list<array{0: string, 1: string, 2?: array<string, scalar>, 3?: int}> $requests method, path, query, timeout
 *
 * @return list<array{status: int, body: string, error: ?string}>
 */
function docker_multi(array $requests, int $maxBytes = 4 << 20): array
{
    $multi = curl_multi_init();
    $handles = [];
    $bodies = [];
    foreach ($requests as $i => $request) {
        [$method, $path] = $request;
        $query = $request[2] ?? [];
        $bodies[$i] = '';
        $ch = curl_init('http://docker'.$path.($query ? '?'.http_build_query($query) : ''));
        curl_setopt_array($ch, [
            \CURLOPT_UNIX_SOCKET_PATH => SOCKET,
            \CURLOPT_CUSTOMREQUEST => $method,
            \CURLOPT_TIMEOUT => $request[3] ?? 10,
            \CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$bodies, $i, $maxBytes): int {
                if (\strlen($bodies[$i]) + \strlen($chunk) > $maxBytes) {
                    return 0; // aborts the transfer
                }
                $bodies[$i] .= $chunk;

                return \strlen($chunk);
            },
        ]);
        if ('POST' === $method) {
            curl_setopt($ch, \CURLOPT_POSTFIELDS, '');
        }
        curl_multi_add_handle($multi, $ch);
        $handles[$i] = $ch;
    }

    do {
        $status = curl_multi_exec($multi, $active);
        if ($active) {
            curl_multi_select($multi);
        }
    } while ($active && \CURLM_OK === $status);

    $results = [];
    while (false !== ($info = curl_multi_info_read($multi))) {
        $i = array_search($info['handle'], $handles, true);
        $results[$i] = \CURLE_OK === $info['result'] ? null : (\CURLE_WRITE_ERROR === $info['result'] ? 'response too large' : curl_strerror($info['result']));
    }

    $out = [];
    foreach ($handles as $i => $ch) {
        $out[$i] = [
            'status' => (int) curl_getinfo($ch, \CURLINFO_RESPONSE_CODE),
            'body' => $bodies[$i],
            'error' => $results[$i] ?? null,
        ];
        curl_multi_remove_handle($multi, $ch);
    }
    curl_multi_close($multi);
    ksort($out);

    return array_values($out);
}

function docker(string $method, string $path, array $query = [], int $timeout = 10, int $maxBytes = 4 << 20): array
{
    $result = docker_multi([[$method, $path, $query, $timeout]], $maxBytes)[0];
    if (null !== $result['error']) {
        throw new HttpError('Docker API: '.$result['error'], 502);
    }

    return $result;
}

function docker_error(array $result): string
{
    return json_decode($result['body'], true)['message'] ?? ('HTTP '.$result['status']);
}

/**
 * @param list<string> $labelFilters
 *
 * @return list<array<string, mixed>>
 */
function list_containers(array $labelFilters): array
{
    $result = docker('GET', '/containers/json', ['all' => '1', 'filters' => json_encode(['label' => $labelFilters])]);
    if (200 !== $result['status']) {
        throw new HttpError('Docker API: '.docker_error($result), 502);
    }

    return json_decode($result['body'], true, 512, \JSON_THROW_ON_ERROR);
}

/** Only what the dashboard needs: review labels and the compose project / service. */
function slim(array $c): array
{
    $labels = array_filter(
        $c['Labels'] ?? [],
        static fn (string $key): bool => str_starts_with($key, 'review.') || \in_array($key, ['com.docker.compose.project', 'com.docker.compose.service'], true),
        \ARRAY_FILTER_USE_KEY,
    );

    return [
        'Id' => $c['Id'] ?? '',
        'Names' => $c['Names'] ?? [],
        'Labels' => $labels,
        'State' => $c['State'] ?? 'unknown',
        'Status' => $c['Status'] ?? '',
        'Created' => $c['Created'] ?? 0,
    ];
}

/**
 * @return list<array<string, mixed>>
 */
function card_containers(array $card): array
{
    $filters = 'branch' === $card['type']
        ? ['review.type=branch', 'review.branch='.$card['ref']]
        : ['review.mr='.(int) $card['ref']];

    return array_values(array_filter(
        list_containers($filters),
        static fn (array $c): bool => card_matches($c['Labels'] ?? [], $card),
    ));
}

function container_name(array $c): string
{
    return ltrim($c['Names'][0] ?? substr($c['Id'] ?? '', 0, 12), '/');
}

// --- Logs ----------------------------------------------------------------------------------

/**
 * @return ?array{0: int, 1: int} seconds and nanoseconds of an RFC 3339 timestamp
 */
function parse_ts(string $ts): ?array
{
    if (!preg_match('/^(\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d)(?:\.(\d{1,9}))?(Z|[+-]\d\d:\d\d)$/', $ts, $m)) {
        return null;
    }
    $date = DateTimeImmutable::createFromFormat('Y-m-d\TH:i:sP', $m[1].('Z' === $m[3] ? '+00:00' : $m[3]));

    return false === $date ? null : [$date->getTimestamp(), (int) str_pad($m[2], 9, '0')];
}

/**
 * Splits Docker's log stream (multiplexed with 8-byte frame headers, raw for TTY containers)
 * into lines with timestamp and stream.
 *
 * @return list<array{ts: string, stream: string, text: string}>
 */
function parse_logs(string $raw, bool $tty): array
{
    $chunks = [];
    if ($tty) {
        $chunks[] = ['stdout', $raw];
    } else {
        $offset = 0;
        $length = \strlen($raw);
        while ($offset + 8 <= $length) {
            $size = unpack('N', $raw, $offset + 4)[1];
            $chunks[] = [2 === \ord($raw[$offset]) ? 'stderr' : 'stdout', substr($raw, $offset + 8, $size)];
            $offset += 8 + $size;
        }
    }

    $lines = [];
    $ts = '';
    foreach ($chunks as [$stream, $payload]) {
        foreach (explode("\n", $payload) as $i => $line) {
            if ('' === $line && $i > 0) {
                continue; // trailing newline
            }
            $line = rtrim($line, "\r");
            if (preg_match('/^(\d{4}-\d\d-\d\dT[0-9:.]+(?:Z|[+-]\d\d:\d\d)) ?(.*)$/s', $line, $m)) {
                [, $ts, $line] = $m;
            }
            $lines[] = ['ts' => $ts, 'stream' => $stream, 'text' => $line];
        }
    }

    return $lines;
}

/**
 * The container NAME of the card from the query, inspected.
 *
 * @return array<string, mixed>
 */
function requested_container(array $card): array
{
    $name = (string) ($_GET['container'] ?? '');
    if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,254}$/', $name)) {
        throw new HttpError('Invalid container name', 400);
    }

    $inspect = docker('GET', '/containers/'.rawurlencode($name).'/json');
    if (404 === $inspect['status']) {
        throw new HttpError('Container not found', 404);
    }
    if (200 !== $inspect['status']) {
        throw new HttpError('Docker API: '.docker_error($inspect), 502);
    }
    $container = json_decode($inspect['body'], true, 512, \JSON_THROW_ON_ERROR);
    // The same answer as for a missing container, so tokens can't probe other containers
    if (!card_matches($container['Config']['Labels'] ?? [], $card)) {
        throw new HttpError('Container not found', 404);
    }

    return $container;
}

/**
 * @return ?array{0: int, 1: int} the "since" query parameter
 */
function requested_since(): ?array
{
    if ('' === ($_GET['since'] ?? '')) {
        return null;
    }

    return parse_ts((string) $_GET['since']) ?? throw new HttpError('Invalid since timestamp', 400);
}

/**
 * Docker includes entries at exactly "since", the client already has them.
 *
 * @param list<array{ts: string, stream: string, text: string}> $lines
 */
function newer_than(array $lines, ?array $since): array
{
    if (null === $since) {
        return $lines;
    }

    return array_values(array_filter($lines, static fn (array $l): bool => (parse_ts($l['ts']) ?? [\PHP_INT_MAX, 0]) > $since));
}

function handle_logs(array $claims): never
{
    $container = requested_container(card_from_claims($claims));
    $since = requested_since();
    $tail = (int) ($_GET['tail'] ?? DEFAULT_TAIL);
    $tail = max(1, min(MAX_TAIL, $tail > 0 ? $tail : DEFAULT_TAIL));

    $query = ['stdout' => '1', 'stderr' => '1', 'timestamps' => '1', 'tail' => (string) $tail];
    if (null !== $since) {
        $query['since'] = sprintf('%d.%09d', ...$since);
    }
    $result = docker('GET', '/containers/'.rawurlencode($container['Id']).'/logs', $query, 20, MAX_LOG_BYTES);
    if (200 !== $result['status']) {
        throw new HttpError('Docker API: '.docker_error($result), 502);
    }

    respond(200, [
        'container' => ltrim($container['Name'] ?? '', '/'),
        'state' => $container['State']['Status'] ?? 'unknown',
        'lines' => newer_than(parse_logs($result['body'], (bool) ($container['Config']['Tty'] ?? false)), $since),
    ]);
}

// --- Streams -------------------------------------------------------------------------------

/**
 * Starts an NDJSON response and returns the function sending one message (one JSON line).
 */
function stream_begin(): Closure
{
    set_time_limit(0);
    http_response_code(200);
    header('Content-Type: application/x-ndjson');
    header('Cache-Control: no-store');
    header('X-Accel-Buffering: no');

    return static function (array $message): void {
        echo json_encode($message, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE), "\n";
        flush();
    };
}

/**
 * Follows a streaming Docker API response until it ends, the deadline passes or the client goes
 * away, and sends {"ping": true} every few seconds meanwhile. $consume gets the received bytes
 * by reference and removes what it could process, so partial messages wait for the next chunk.
 *
 * @param callable(string &$buffer): void $consume
 *
 * @return ?string why the stream ended: "eof", "time limit", a Docker error, null if the client left
 */
function follow_docker(string $path, array $query, int $deadline, Closure $send, callable $consume): ?string
{
    $buffer = '';
    $status = 0;
    $ch = curl_init('http://docker'.$path.'?'.http_build_query($query));
    curl_setopt_array($ch, [
        \CURLOPT_UNIX_SOCKET_PATH => SOCKET,
        \CURLOPT_HEADERFUNCTION => static function ($ch, string $header) use (&$status): int {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $m)) {
                $status = (int) $m[1];
            }

            return \strlen($header);
        },
        \CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$buffer, &$status, $consume): int {
            $buffer .= $chunk;
            if (200 === $status) {
                $consume($buffer);
            } elseif (\strlen($buffer) > 65536) {
                return 0; // error bodies are small
            }

            return \strlen($chunk);
        },
    ]);

    $multi = curl_multi_init();
    curl_multi_add_handle($multi, $ch);
    $lastPing = time();
    $end = 'time limit';
    do {
        curl_multi_exec($multi, $active);
        if (!$active) {
            $end = 200 === $status ? 'eof' : 'Docker API: '.(json_decode($buffer, true)['message'] ?? 'HTTP '.$status);
            break;
        }
        curl_multi_select($multi, 1.0);
        if (time() - $lastPing >= STREAM_PING_SECONDS) {
            $send(['ping' => true]);
            $lastPing = time();
        }
        if (connection_aborted()) {
            $end = null;
            break;
        }
    } while (time() < $deadline);

    curl_multi_remove_handle($multi, $ch);
    curl_multi_close($multi);

    return $end;
}

/**
 * Live log stream (Docker follow=1) as NDJSON, one object per line:
 *   {"container": "…", "state": "running"}   first line
 *   {"lines": [...]}                           new log lines
 *   {"ping": true}                             keep-alive every few seconds
 *   {"end": "reason"}                          the stream ends (container stopped, time limit, token expiry)
 * Without "since" only new lines are sent; the client loads the history via /logs first.
 */
function handle_logs_stream(array $claims): never
{
    $container = requested_container(card_from_claims($claims));
    $since = requested_since();
    $tty = (bool) ($container['Config']['Tty'] ?? false);

    $query = ['stdout' => '1', 'stderr' => '1', 'timestamps' => '1', 'follow' => '1'];
    if (null !== $since) {
        $query += ['since' => sprintf('%d.%09d', ...$since), 'tail' => 'all'];
    } else {
        $query['tail'] = '0';
    }

    $send = stream_begin();
    $send(['container' => ltrim($container['Name'] ?? '', '/'), 'state' => $container['State']['Status'] ?? 'unknown']);

    // Docker frames (or raw TTY output) may be split across chunks: only complete ones are parsed
    $end = follow_docker(
        '/containers/'.rawurlencode($container['Id']).'/logs',
        $query,
        min(time() + STREAM_MAX_SECONDS, (int) $claims['exp']),
        $send,
        static function (string &$buffer) use ($tty, $since, $send): void {
            if ($tty) {
                $cut = strrpos($buffer, "\n");
                $cut = false === $cut ? 0 : $cut + 1;
            } else {
                $cut = 0;
                while (\strlen($buffer) - $cut >= 8) {
                    $size = unpack('N', $buffer, $cut + 4)[1];
                    if (\strlen($buffer) - $cut < 8 + $size) {
                        break;
                    }
                    $cut += 8 + $size;
                }
            }
            if (0 === $cut) {
                return;
            }
            $lines = newer_than(parse_logs(substr($buffer, 0, $cut), $tty), $since);
            $buffer = substr($buffer, $cut);
            if ($lines) {
                $send(['lines' => $lines]);
            }
        },
    );

    if (null !== $end) {
        $send(['end' => 'eof' === $end ? 'container stopped' : $end]);
    }
    exit;
}

/** Docker container events that change what the dashboard shows. */
const DASHBOARD_EVENTS = ['create', 'start', 'restart', 'die', 'stop', 'kill', 'pause', 'unpause', 'destroy', 'rename', 'health_status'];

/**
 * Container events of review containers as NDJSON, see handle_logs_stream() for the format:
 *   {"event": {"action": "start", "container": "…", "card": {type, project, ref}, "time": 1797…}}
 * The labels of the event tell which card it belongs to; events of other containers are dropped.
 */
function handle_events(array $claims): never
{
    $send = stream_begin();
    $send(['ready' => true]);

    $end = follow_docker(
        '/events',
        ['filters' => json_encode(['type' => ['container'], 'event' => DASHBOARD_EVENTS])],
        min(time() + STREAM_MAX_SECONDS, (int) $claims['exp']),
        $send,
        static function (string &$buffer) use ($send): void {
            $cut = strrpos($buffer, "\n");
            if (false === $cut) {
                return;
            }
            $events = explode("\n", substr($buffer, 0, $cut));
            $buffer = substr($buffer, $cut + 1);
            foreach ($events as $json) {
                $event = json_decode($json, true);
                if (!\is_array($event)) {
                    continue;
                }
                $labels = $event['Actor']['Attributes'] ?? [];
                $type = 'branch' === ($labels['review.type'] ?? 'mr') ? 'branch' : 'mr';
                $ref = 'branch' === $type ? ($labels['review.branch'] ?? '') : (string) (int) ($labels['review.mr'] ?? 0);
                if ('' === $ref || '0' === $ref) {
                    continue; // not a review container
                }
                $send(['event' => [
                    // "health_status: healthy" → "health_status"
                    'action' => explode(':', (string) ($event['Action'] ?? ''))[0],
                    'container' => (string) ($labels['name'] ?? ''),
                    'card' => ['type' => $type, 'project' => (string) ($labels['review.project'] ?? ''), 'ref' => $ref],
                    'time' => (int) ($event['timeNano'] ?? 0),
                ]]);
            }
        },
    );

    if (null !== $end) {
        $send(['end' => $end]);
    }
    exit;
}

// --- Stop / start --------------------------------------------------------------------------

function handle_control(string $action, array $claims): never
{
    $card = card_from_claims($claims);
    $user = \is_string($claims['sub'] ?? null) && '' !== $claims['sub'] ? $claims['sub'] : 'anonymous';

    $containers = card_containers($card);
    if (!$containers) {
        throw new HttpError('No containers found for '.card_label($card), 404);
    }

    // Start sub-services (database, …) before the apps that depend on them
    $phases = 'stop' === $action
        ? [$containers]
        : [
            array_filter($containers, static fn (array $c): bool => 'app' !== ($c['Labels']['review.role'] ?? 'app')),
            array_filter($containers, static fn (array $c): bool => 'app' === ($c['Labels']['review.role'] ?? 'app')),
        ];

    $report = [];
    $ok = true;
    foreach ($phases as $phase) {
        $phase = array_values($phase);
        if (!$phase) {
            continue;
        }
        $results = docker_multi(array_map(
            static fn (array $c): array => 'stop' === $action
                ? ['POST', '/containers/'.$c['Id'].'/stop', ['t' => STOP_TIMEOUT], STOP_TIMEOUT + 20]
                : ['POST', '/containers/'.$c['Id'].'/start', [], 30],
            $phase,
        ));
        foreach ($phase as $i => $c) {
            $r = $results[$i];
            $result = match (true) {
                null !== $r['error'] => 'error: '.$r['error'],
                204 === $r['status'] => 'stop' === $action ? 'stopped' : 'started',
                304 === $r['status'] => 'stop' === $action ? 'already stopped' : 'already running',
                default => 'error: '.docker_error($r),
            };
            $ok = $ok && !str_starts_with($result, 'error');
            $report[] = ['container' => container_name($c), 'result' => $result];
        }
    }

    audit(sprintf('%s %s by %s: %s', $action, card_label($card), $user,
        implode(', ', array_map(static fn (array $r): string => $r['container'].' '.$r['result'], $report))));

    respond($ok ? 200 : 502, ['ok' => $ok, 'action' => $action, 'containers' => $report]);
}

// --- Router --------------------------------------------------------------------------------

function bearer_token(): string
{
    foreach (getallheaders() as $name => $value) {
        if ('authorization' === strtolower($name) && preg_match('/^Bearer\s+(\S+)$/i', $value, $m)) {
            return $m[1];
        }
    }
    throw new HttpError('Token required', 401);
}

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
