<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\Attribute;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PTGS\TypeBridge\Attribute\McpEffect;

final class McpEffectTest extends TestCase
{
    /**
     * Which effects a route's declared methods allow. Only a route whose every method says the same
     * is held to it; the order of the methods never matters.
     *
     * @return iterable<string, array{list<string>, McpEffect, bool}>
     */
    public static function claims(): iterable
    {
        // A GET only reads.
        yield 'GET, read-only' => [['GET'], McpEffect::ReadOnly, true];
        yield 'GET, additive' => [['GET'], McpEffect::Additive, false];
        yield 'GET, destructive' => [['GET'], McpEffect::Destructive, false];
        yield 'GET and HEAD, destructive' => [['GET', 'HEAD'], McpEffect::Destructive, false];
        yield 'get in lower case, additive' => [['get'], McpEffect::Additive, false];

        // A route answering only writes writes, and a DELETE alone removes.
        yield 'DELETE, read-only' => [['DELETE'], McpEffect::ReadOnly, false];
        yield 'DELETE, additive' => [['DELETE'], McpEffect::Additive, false];
        yield 'DELETE, destructive' => [['DELETE'], McpEffect::Destructive, true];
        yield 'PATCH, read-only' => [['PATCH'], McpEffect::ReadOnly, false];
        yield 'PUT, additive' => [['PUT'], McpEffect::Additive, true];
        yield 'PUT and PATCH, destructive' => [['PUT', 'PATCH'], McpEffect::Destructive, true];
        yield 'PUT and DELETE, additive' => [['PUT', 'DELETE'], McpEffect::Additive, true];

        // A POST may carry a query, so it may be anything.
        yield 'POST, read-only' => [['POST'], McpEffect::ReadOnly, true];
        yield 'POST, additive' => [['POST'], McpEffect::Additive, true];
        yield 'POST, destructive' => [['POST'], McpEffect::Destructive, true];

        // A route that mixes a read and a write may write on either: its action says what it does.
        yield 'GET and POST, destructive' => [['GET', 'POST'], McpEffect::Destructive, true];
        yield 'POST and GET, destructive' => [['POST', 'GET'], McpEffect::Destructive, true];
        yield 'GET and DELETE, read-only' => [['GET', 'DELETE'], McpEffect::ReadOnly, true];

        // A route that declares no method answers every one.
        yield 'no method, destructive' => [[], McpEffect::Destructive, true];
        yield 'no method, read-only' => [[], McpEffect::ReadOnly, true];
    }

    /**
     * @param list<string> $methods
     */
    #[DataProvider('claims')]
    public function testARouteAllowsOnlyTheEffectsItsMethodsCanHave(array $methods, McpEffect $effect, bool $allowed): void
    {
        $refusal = $effect->refusalFor($methods);

        if ($allowed) {
            self::assertNull($refusal);
        } else {
            self::assertIsString($refusal);
        }
    }

    public function testEachEffectMapsToMcpsTwoHints(): void
    {
        self::assertSame([true, false], [McpEffect::ReadOnly->isReadOnly(), McpEffect::ReadOnly->isDestructive()]);
        self::assertSame([false, false], [McpEffect::Additive->isReadOnly(), McpEffect::Additive->isDestructive()]);
        self::assertSame([false, true], [McpEffect::Destructive->isReadOnly(), McpEffect::Destructive->isDestructive()]);
    }
}
