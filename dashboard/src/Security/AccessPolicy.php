<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Who is looking at the dashboard and what they may do.
 *
 * The user comes from the headers Traefik sets after authentication (oauth2-proxy for oidc,
 * basicAuth headerField for basic). The review-auth middleware removes these headers from
 * incoming requests first, and the dashboard is only reachable through Traefik, so they
 * can't be forged.
 *
 * Logs are available to everyone with dashboard access. Stop / start: if DASHBOARD_ADMINS is
 * set, only the users listed there (user name or e-mail), otherwise everyone.
 */
final class AccessPolicy
{
    private const array USER_HEADERS = ['X-Auth-Request-Preferred-Username', 'X-Auth-Request-Email', 'X-Auth-Request-User'];

    public function __construct(
        private readonly RequestStack $requests,
        #[Autowire(env: 'DASHBOARD_ADMINS')] private readonly string $admins,
    ) {
    }

    /** Display name of the current user, null if unknown (AUTH_MODE=none). */
    public function user(): ?string
    {
        return $this->identities()[0] ?? null;
    }

    public function canControl(): bool
    {
        $admins = $this->admins();
        if (!$admins) {
            return true;
        }

        return [] !== array_intersect(array_map(strtolower(...), $this->identities()), $admins);
    }

    /**
     * Rejects cross-origin requests for state-changing endpoints. Review apps run on sibling
     * subdomains and share the login cookie, so SameSite cookies alone don't protect us.
     * Requiring a JSON body additionally forces a CORS preflight, which the dashboard never allows.
     */
    public function isSameOrigin(Request $request): bool
    {
        $origin = $request->headers->get('Origin');
        if (null === $origin || !str_starts_with((string) $request->headers->get('Content-Type'), 'application/json')) {
            return false;
        }
        $host = parse_url($origin, \PHP_URL_HOST);
        $port = parse_url($origin, \PHP_URL_PORT);
        if (!\is_string($host)) {
            return false;
        }

        return strtolower($host.(null !== $port ? ':'.$port : '')) === strtolower((string) $request->headers->get('Host'));
    }

    /**
     * @return list<string>
     */
    private function identities(): array
    {
        $request = $this->requests->getMainRequest();
        if (null === $request) {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map(static fn (string $h): string => trim((string) $request->headers->get($h)), self::USER_HEADERS),
            static fn (string $v): bool => '' !== $v,
        )));
    }

    /**
     * @return list<string>
     */
    private function admins(): array
    {
        return array_values(array_filter(array_map(
            static fn (string $a): string => strtolower(trim($a)),
            explode(',', $this->admins),
        )));
    }
}
