<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Security\AccessPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class AccessPolicyTest extends TestCase
{
    private static function policy(string $admins, array $headers = []): AccessPolicy
    {
        $request = Request::create('https://reviews.example.org/');
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }
        $stack = new RequestStack();
        $stack->push($request);

        return new AccessPolicy($stack, $admins);
    }

    public function testEveryoneMayControlWithoutAdmins(): void
    {
        self::assertTrue(self::policy('')->canControl());
        self::assertTrue(self::policy(' , ')->canControl());
        self::assertNull(self::policy('')->user());
    }

    public function testOnlyListedAdminsMayControl(): void
    {
        self::assertTrue(self::policy('kay, ops@example.org', ['X-Auth-Request-User' => 'Kay'])->canControl());
        self::assertTrue(self::policy('kay,ops@example.org', ['X-Auth-Request-User' => '4711', 'X-Auth-Request-Email' => 'OPS@example.org'])->canControl());
        self::assertTrue(self::policy('kay', ['X-Auth-Request-Preferred-Username' => 'kay', 'X-Auth-Request-User' => '4711'])->canControl());
        self::assertFalse(self::policy('kay', ['X-Auth-Request-User' => 'bob'])->canControl());
        self::assertFalse(self::policy('kay')->canControl(), 'no user (AUTH_MODE=none) with admins set');
    }

    public function testUserPrefersUserNameThenEmail(): void
    {
        self::assertSame('kay', self::policy('', ['X-Auth-Request-Preferred-Username' => 'kay', 'X-Auth-Request-Email' => 'k@example.org', 'X-Auth-Request-User' => '4711'])->user());
        self::assertSame('k@example.org', self::policy('', ['X-Auth-Request-Email' => 'k@example.org', 'X-Auth-Request-User' => '4711'])->user());
        self::assertSame('bob', self::policy('', ['X-Auth-Request-User' => 'bob'])->user());
    }

    /**
     * @return iterable<string, array{array<string, string>, bool}>
     */
    public static function origins(): iterable
    {
        $json = ['Content-Type' => 'application/json'];
        yield 'same origin' => [['Origin' => 'https://reviews.example.org'] + $json, true];
        yield 'same origin, charset' => [['Origin' => 'https://reviews.example.org', 'Content-Type' => 'application/json; charset=utf-8'], true];
        yield 'review app on a sibling subdomain' => [['Origin' => 'https://mr-42.example.org'] + $json, false];
        yield 'look-alike host' => [['Origin' => 'https://reviews.example.org.evil.test'] + $json, false];
        yield 'other port' => [['Origin' => 'https://reviews.example.org:8443'] + $json, false];
        yield 'no origin' => [$json, false];
        yield 'null origin' => [['Origin' => 'null'] + $json, false];
        yield 'form post' => [['Origin' => 'https://reviews.example.org', 'Content-Type' => 'application/x-www-form-urlencoded'], false];
        yield 'no content type' => [['Origin' => 'https://reviews.example.org'], false];
    }

    #[DataProvider('origins')]
    public function testSameOrigin(array $headers, bool $expected): void
    {
        $request = Request::create('https://reviews.example.org/api/environments/stop', 'POST');
        $request->headers->remove('Content-Type');
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        self::assertSame($expected, self::policy('')->isSameOrigin($request));
    }
}
