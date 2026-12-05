<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Model;

use PTGS\TypeBridge\Attribute\McpEffect;

/**
 * The resolved MCP-tool facet of an endpoint contract: present only when the controller method
 * carries #[McpTool]. Name, description and title are the resolved values (attribute overrides
 * applied, defaults filled in — a description always resolves, from the attribute, the project's
 * documentation attribute or the docblock; a title from the attribute or the name); the effect and
 * openWorld are as the attribute states them; httpMethod comes from #[Route], httpPath
 * from the router when the collector has one (the served path, prefixes included) and from
 * #[Route] otherwise; scopes are the auth-scope values read from the project's scope attribute
 * (empty when the project does not configure one); headers are the arguments the method's own
 * parameters say are read from a request header (empty when the project configures none, or the
 * method takes none).
 */
final readonly class CollectedMcpTool
{
    /**
     * @param list<string> $scopes
     * @param string|null  $unserved why the application, as it is deployed, serves no route for the
     *        tool: the manifest fails on it, which the TypeScript, describing the endpoint as its
     *        route does, does not
     * @param string|null  $unreadable why what the tool takes can't be read as far as describing it
     *        needs ({@see \PTGS\TypeBridge\Collector\UnreadableContract}): the manifest fails on it too
     * @param string|null  $openWorldReason what an open tool reaches outside, as #[McpTool] says, for
     *        the application's own reporting; null when it gives none
     * @param list<CollectedMcpHeader> $headers the arguments it sends in a request header
     */
    public function __construct(
        public string $name,
        public string $description,
        public string $httpMethod,
        public string $httpPath,
        public McpEffect $effect,
        public string $title,
        public bool $openWorld,
        public array $scopes = [],
        public ?string $unserved = null,
        public ?string $unreadable = null,
        public ?string $openWorldReason = null,
        public array $headers = [],
    ) {}
}
