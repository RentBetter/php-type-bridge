<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Attribute;

use Attribute;

/**
 * Opt-in marker that exposes the annotated controller method as a generated MCP tool. The method
 * must also carry #[ApiResponses]; the tool's input/output JSON Schemas are derived from the
 * endpoint's request and response contracts, and its HTTP method + path from #[Route].
 *
 * Only endpoints explicitly marked with #[McpTool] become tools — the contract surface and the
 * tool surface are intentionally decoupled, so adding an API endpoint never silently exposes it
 * to MCP clients.
 *
 * Every tool states what it does (`effect`) and whether it reaches outside (`openWorld`), so the
 * attribute reads as the whole claim: there is no default to know.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final readonly class McpTool
{
    /**
     * @param McpEffect   $effect      What the tool does to the application's data: ReadOnly,
     *                                 Additive or Destructive ({@see McpEffect}). A route that
     *                                 declares GET is ReadOnly, and saying otherwise fails
     *                                 collection; a POST that only reads says ReadOnly too.
     * @param bool        $openWorld   Whether what the tool does or returns can cross the
     *                                 application's own edge, judged from the person's side rather
     *                                 than by where it runs. Open: it messages or publishes to a
     *                                 person or organisation (an email or SMS, a reply on a thread, a
     *                                 listing on a third party's site, a payment instruction), or
     *                                 brings in content the application doesn't control (a web
     *                                 search, fetching a URL). Closed: it reads or changes the
     *                                 application's own data, however that data is hosted and
     *                                 whatever processors work on it for the application. An alert or
     *                                 notice to the application's own team (a monitoring email, a
     *                                 post to its own chat channel) is its own monitoring, not the
     *                                 open world, so it leaves a tool closed.
     * @param string|null $name        Override the derived tool name (defaults to the endpoint name).
     * @param string|null $description LLM-facing tool description. Omitted, the tool inherits the
     *                                 project's endpoint-documentation attribute on the same method
     *                                 (the `mcpDescriptionAttribute` config), else the method's
     *                                 docblock summary; a tool with none fails generation. Set it
     *                                 only where the model needs different wording than the docs.
     * @param string|null $title       What a client shows the person for this tool, in plain words.
     *                                 Defaults to the tool name split into words ("ListAccountFeatures"
     *                                 becomes "List account features"); set it where that reads wrong.
     * @param string|null $openWorldReason What an open tool reaches outside, and how: for the
     *                                 application's own reporting on its open tools. It goes in the
     *                                 manifest as `openWorldReason`, so whoever may read the manifest
     *                                 reads it, but it is no MCP field: a runtime forwards
     *                                 `annotations`, not this, to an MCP client. A tool that gives
     *                                 one is open: with `openWorld: false`, or left blank, it fails
     *                                 collection.
     */
    public function __construct(
        public McpEffect $effect,
        public bool $openWorld,
        public ?string $name = null,
        public ?string $description = null,
        public ?string $title = null,
        public ?string $openWorldReason = null,
    ) {}
}
