<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Docker\Card;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class CardTest extends TestCase
{
    public function testFromMrAndBranch(): void
    {
        $mr = Card::fromArray(['project' => 'group/app', 'mr' => 42]);
        self::assertSame(['type' => 'mr', 'project' => 'group/app', 'ref' => '42'], $mr?->toArray());
        self::assertSame('group/app !42', $mr->label());
        self::assertSame(['project' => 'group/app', 'mr' => '42'], $mr->toQuery());

        $branch = Card::fromArray(['project' => 'group/app', 'branch' => 'release/1.0']);
        self::assertSame(['type' => 'branch', 'project' => 'group/app', 'ref' => 'release/1.0'], $branch?->toArray());
        self::assertSame('group/app release/1.0', $branch->label());
    }

    public function testFromTokenClaim(): void
    {
        $card = Card::fromArray(['type' => 'branch', 'project' => '', 'ref' => 'main']);
        self::assertSame(['type' => 'branch', 'project' => '', 'ref' => 'main'], $card?->toArray());
    }

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function invalid(): iterable
    {
        yield 'nothing' => [[]];
        yield 'only project' => [['project' => 'group/app']];
        yield 'mr zero' => [['project' => 'a', 'mr' => 0]];
        yield 'mr negative' => [['project' => 'a', 'mr' => '-1']];
        yield 'mr not numeric' => [['project' => 'a', 'mr' => '42abc']];
        yield 'mr as list' => [['project' => 'a', 'mr' => [42]]];
        yield 'empty branch' => [['project' => 'a', 'branch' => '']];
        yield 'project not a string' => [['project' => ['x'], 'mr' => 1]];
        yield 'unknown type' => [['type' => 'tag', 'project' => 'a', 'ref' => 'v1']];
        yield 'too long' => [['project' => 'a', 'branch' => str_repeat('x', 256)]];
    }

    #[DataProvider('invalid')]
    public function testRejectsInvalidInput(array $data): void
    {
        self::assertNull(Card::fromArray($data));
    }

    public function testFromQuery(): void
    {
        self::assertSame('group/app !7', Card::fromQuery(Request::create('/logs?project=group/app&mr=7'))?->label());
        self::assertSame('main', Card::fromQuery(Request::create('/logs?branch=main'))?->label());
        self::assertNull(Card::fromQuery(Request::create('/logs?project=group/app')));
    }

    public function testMatchesEnvironmentsOfTheProviderOnly(): void
    {
        $card = Card::fromArray(['project' => 'group/app', 'mr' => 42]);
        self::assertTrue($card->matches(['project' => 'group/app', 'mr' => 42]));
        self::assertFalse($card->matches(['project' => 'other/app', 'mr' => 42]));
        self::assertFalse($card->matches(['project' => 'group/app', 'mr' => 43]));
        self::assertFalse($card->matches(['project' => 'group/app', 'branch' => '42']));
    }
}
