<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Attribute;

/**
 * What an MCP tool does to the application's data, which a client weighs before it runs the tool:
 * one it may run without asking, one it confirms first. #[McpTool] states it on every tool, so the
 * attribute reads as the whole claim rather than as defaults the reader has to know.
 *
 * The manifest carries it as MCP's own `readOnlyHint` and `destructiveHint`. Two booleans would allow
 * a fourth state, read-only and destructive at once, which no tool can be.
 */
enum McpEffect
{
    /**
     * Changes nothing: a lookup, a list, a search, a query. A client may run it without asking. A
     * route that declares GET is this and nothing else; a POST that only reads, such as a query sent
     * in the body, says so too.
     */
    case ReadOnly;

    /**
     * Adds to what is there without changing or removing any of it: a create, a recorded run. A
     * client may still confirm it, but nothing the caller had is lost.
     */
    case Additive;

    /**
     * May change or remove what is there: an update, a reorder, a delete, a setting switched. A
     * client asks before it runs.
     */
    case Destructive;

    public function isReadOnly(): bool
    {
        return self::ReadOnly === $this;
    }

    public function isDestructive(): bool
    {
        return self::Destructive === $this;
    }

    /**
     * Why a route that declares these methods can't have this effect, or null when it can. Only a
     * route whose every method says the same is held to it: one answering GET alone only reads, and
     * one answering only PUT, PATCH or DELETE writes, as a DELETE alone removes. A route that mixes
     * reads and writes, or takes POST (which may carry a query), or declares none and so answers
     * every method, may claim any effect: what its action does is the endpoint's to say.
     *
     * @param list<string> $methods the route's declared methods; none means it answers every one
     */
    public function refusalFor(array $methods): ?string
    {
        $methods = array_values(array_unique(array_map(strtoupper(...), $methods)));
        if ([] === $methods) {
            return null;
        }

        if ([] === array_diff($methods, ['GET', 'HEAD'])) {
            return self::ReadOnly === $this ? null : 'a route answering only GET only reads, so it is McpEffect::ReadOnly';
        }

        if ([] !== array_intersect($methods, ['GET', 'HEAD', 'POST'])) {
            return null;
        }

        if (self::ReadOnly === $this) {
            return 'a route answering only PUT, PATCH or DELETE writes, so it is McpEffect::Additive or McpEffect::Destructive';
        }

        if (self::Additive === $this && ['DELETE'] === $methods) {
            return 'a route answering only DELETE removes, so it is McpEffect::Destructive';
        }

        return null;
    }
}
