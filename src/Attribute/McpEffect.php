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
}
