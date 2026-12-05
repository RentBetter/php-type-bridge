<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Config;

use PTGS\TypeBridge\Routing\RoutePathResolver;
use PTGS\TypeBridge\Support\AttributeText;
use RuntimeException;

/**
 * Top-level TypeBridge configuration. Holds the TypeScript naming rules and
 * the `preserveNull` list (fields where null is meaningful and must be
 * emitted as `field: T | null` rather than `field?: T`).
 */
final readonly class TypeBridgeConfig
{
    /**
     * @param list<string> $preserveNull entries of the form "ShapeName.fieldName"
     *   where the shape name matches the @phpstan-type alias (or class short name
     *   for `_self` shapes). Fields listed here must be annotated `T|null`; all
     *   other nullable fields must be annotated `?T`.
     * @param array<string, string> $requirementTypes route-parameter requirement regex => TS
     *   type, merged over the bundle's Symfony Requirement defaults to refine derived path-param
     *   types (e.g. a project's own short-uuid pattern => "string")
     * @param string|null $mcpScopeAttribute FQCN of the project's auth-scope attribute (e.g. a
     *   TokenAccess attribute). When set, every #[McpTool] endpoint must carry it — its string /
     *   string-backed-enum values are collected into the tool's `scopes` in the MCP manifest,
     *   and generation fails for a tool without one (an unguessable-scope tool would be
     *   uncallable or ungated).
     * @param string|null $mcpScopeProperty name of the one property on that attribute holding the
     *   scopes. Omitted, every public property is read — safe only for an attribute whose
     *   properties are all scopes. Name it when the attribute carries anything else, or those
     *   values are silently collected as scopes too: an `entities` map of route param => entity
     *   class would contribute the class names, producing tools gated on scopes that cannot exist.
     * @param string|null $mcpDescriptionAttribute FQCN of the project's endpoint-documentation
     *   attribute (e.g. a Spec\Api attribute). When set, an #[McpTool] that omits its own
     *   `description` inherits this attribute's text from the same method, so an endpoint's
     *   description is authored once. A tool resolves its description from its own attribute
     *   first, then this one, then the method's docblock summary — and fails generation when
     *   none of the three has text.
     * @param string|null $mcpDescriptionProperty name of the property on that attribute holding
     *   the text: a string, or a list of strings joined with a space. `description` when omitted.
     * @param string|null $mcpParamDescriptionAttribute FQCN of the project's parameter-documentation
     *   attribute (e.g. a Spec\Param attribute), a property-level attribute on a request's data
     *   class. When set, each MCP tool argument a form field binds to a property carrying it is
     *   described by its text, read as the tool's is: a parameter is documented once, where its
     *   value lands.
     * @param string|null $mcpParamDescriptionProperty name of the property on that attribute
     *   holding the text, as `mcpDescriptionProperty` is for the tool's. `description` when omitted.
     * @param array<string, string> $typeAliases project-wide alias name => TypeScript type (e.g.
     *   "UuidStr" => "string"). Declared here rather than as a @phpstan-type on a class, so a
     *   shape can reference the name without every file importing it.
     * @param IncludeConvention $includes how the project marks what a response only sends when a
     *   request asks for it — the `included<T>` generic, the side-load attribute
     * @param string|null $routing the application's routing entrypoint (e.g. `config/routes.yaml`),
     *   relative to $projectDir. When set, an #[McpTool] endpoint's path is the one Symfony
     *   actually serves — routing-config prefixes and class-level #[Route] included — rather
     *   than the method attribute's alone, and a tool whose route the router does not know
     *   fails generation instead of shipping a path the application does not serve. Mirror
     *   `parameters.typeBridge.routing` in phpstan.neon, which drives the same resolution for
     *   the rules.
     * @param string|null $projectDir the directory $routing resolves against. fromFile() sets it
     *   to the config file's own directory; fromArray() takes it as an argument, and refuses
     *   `routing` without one.
     * @param string $routingEnv the env the application is deployed in, whose router serves its tools:
     *   a route confined to another (`#[Route(env: 'dev')]`), or a section of the routing config
     *   for one (`when@dev:`), is served there alone. `prod` unless the config says. Mirror
     *   `parameters.typeBridge.routingEnv` in phpstan.neon.
     * @param bool $clearMissing whether the application submits a request's forms as Symfony does by
     *   default (`$form->submit($data)`, `clearMissing` on, as the bundled RequestFormProcessor
     *   does): a field left out of a body or a query is submitted blank, whatever the method — a
     *   PATCH too — an embedded form's fields each in turn. Off — as before the option was — a field
     *   left out is not submitted, and a POST requires what refuses its blank. Which fields a request
     *   can't go without turns on it.
     * @param Audiences $audiences who each endpoint is for, by the path it is served at: audience =>
     *   path prefix, the longest a path starts with naming its audience (`['admin' => '/admin/',
     *   'customer' => '/']`). Each MCP tool says its audience in the manifest (`audience`), so an
     *   application lists a tool only to its own audience's clients; with audiences configured, a
     *   tool whose path none claims fails generation. None configured, a tool says none.
     * @param list<McpHeaderArgument> $mcpHeaderArguments the tool arguments an application reads from a
     *   request header, each for the controller argument of a class it resolves from it (an `Account`
     *   from `X-Account`): a tool whose method takes one publishes it in its input schema and names
     *   the header in the manifest's `headers`, so a runtime sends it there.
     */
    public function __construct(
        public TypeScriptNaming $typescript = new TypeScriptNaming(),
        public array $preserveNull = [],
        public OutputStructure $output = new OutputStructure(),
        public array $requirementTypes = [],
        public ?string $mcpScopeAttribute = null,
        public ?string $mcpScopeProperty = null,
        public ?string $mcpDescriptionAttribute = null,
        public ?string $mcpDescriptionProperty = null,
        public ?string $mcpParamDescriptionAttribute = null,
        public ?string $mcpParamDescriptionProperty = null,
        public array $typeAliases = [],
        public IncludeConvention $includes = new IncludeConvention(),
        public ?string $routing = null,
        public ?string $projectDir = null,
        public string $routingEnv = 'prod',
        public bool $clearMissing = false,
        public Audiences $audiences = new Audiences(),
        public array $mcpHeaderArguments = [],
    ) {}

    /**
     * What resolves an endpoint's path to the one Symfony serves, when the config names a routing
     * entrypoint; null otherwise. A resolver with no file would answer null for every method, which
     * the collector refuses for an MCP tool as unrouted.
     */
    public function routePathResolver(): ?RoutePathResolver
    {
        if (null === $this->routing || null === $this->projectDir) {
            return null;
        }

        return new RoutePathResolver($this->projectDir, $this->routing, $this->routingEnv);
    }

    /**
     * What reads an MCP tool argument's description off the property it binds, when the config
     * names a parameter-documentation attribute; null otherwise.
     */
    public function mcpParamDescriptions(): ?AttributeText
    {
        if (null === $this->mcpParamDescriptionAttribute) {
            return null;
        }

        return new AttributeText($this->mcpParamDescriptionAttribute, $this->mcpParamDescriptionProperty, 'mcpParamDescriptionProperty');
    }

    public static function fromFile(string $path): self
    {
        if (!is_file($path)) {
            throw new RuntimeException(\sprintf('TypeBridge config file "%s" was not found.', $path));
        }

        $config = require $path;
        if (!is_array($config)) {
            throw new RuntimeException(\sprintf('TypeBridge config file "%s" must return an array.', $path));
        }

        return self::fromArray($config, \dirname(realpath($path) ?: $path));
    }

    /**
     * @param array<int|string, mixed> $config
     * @param string|null $projectDir the directory a `routing` entry resolves against
     */
    public static function fromArray(array $config, ?string $projectDir = null): self
    {
        $allowedKeys = ['typescript', 'preserveNull', 'output', 'requirementTypes', 'mcpScopeAttribute', 'mcpScopeProperty', 'mcpDescriptionAttribute', 'mcpDescriptionProperty', 'mcpParamDescriptionAttribute', 'mcpParamDescriptionProperty', 'typeAliases', 'includes', 'routing', 'routingEnv', 'clearMissing', 'audiences', 'mcpHeaderArguments'];
        $unknownKeys = array_diff(array_keys($config), $allowedKeys);
        if ([] !== $unknownKeys) {
            $unknown = array_values($unknownKeys);
            sort($unknown);

            throw new RuntimeException(\sprintf(
                'Unknown TypeBridge config keys: %s. Allowed: %s.',
                implode(', ', $unknown),
                implode(', ', $allowedKeys),
            ));
        }

        $typescript = TypeScriptNaming::fromArray(
            self::stringKeyedArray($config['typescript'] ?? [], 'typescript'),
        );
        $preserveNull = self::preserveNullList($config['preserveNull'] ?? []);
        $output = OutputStructure::fromArray(self::stringKeyedArray($config['output'] ?? [], 'output'));
        $requirementTypes = self::requirementTypesMap($config['requirementTypes'] ?? []);
        $mcpScopeAttribute = self::attributeClassName($config['mcpScopeAttribute'] ?? null, 'mcpScopeAttribute');
        $mcpScopeProperty = self::attributePropertyName($config['mcpScopeProperty'] ?? null, 'mcpScopeProperty', $mcpScopeAttribute, 'mcpScopeAttribute');
        $mcpDescriptionAttribute = self::attributeClassName($config['mcpDescriptionAttribute'] ?? null, 'mcpDescriptionAttribute');
        $mcpDescriptionProperty = self::attributePropertyName($config['mcpDescriptionProperty'] ?? null, 'mcpDescriptionProperty', $mcpDescriptionAttribute, 'mcpDescriptionAttribute');
        $mcpParamDescriptionAttribute = self::attributeClassName($config['mcpParamDescriptionAttribute'] ?? null, 'mcpParamDescriptionAttribute');
        $mcpParamDescriptionProperty = self::attributePropertyName($config['mcpParamDescriptionProperty'] ?? null, 'mcpParamDescriptionProperty', $mcpParamDescriptionAttribute, 'mcpParamDescriptionAttribute');
        $typeAliases = self::typeAliasesMap($config['typeAliases'] ?? []);
        $includes = IncludeConvention::fromArray(self::stringKeyedArray($config['includes'] ?? [], 'includes'));
        $routing = self::routingPath($config['routing'] ?? null, $projectDir);
        $routingEnv = $config['routingEnv'] ?? 'prod';
        if (!\is_string($routingEnv) || '' === $routingEnv) {
            throw new RuntimeException('TypeBridge config key "routingEnv" must be the name of the env the application is deployed in (e.g. "prod").');
        }
        $clearMissing = $config['clearMissing'] ?? false;
        if (!\is_bool($clearMissing)) {
            throw new RuntimeException('TypeBridge config key "clearMissing" must be a boolean: whether a request body is submitted with Symfony\'s `clearMissing` on.');
        }
        $audiences = Audiences::fromArray($config['audiences'] ?? []);
        $mcpHeaderArguments = McpHeaderArgument::listFromArray($config['mcpHeaderArguments'] ?? []);

        return new self(
            typescript: $typescript,
            preserveNull: $preserveNull,
            output: $output,
            requirementTypes: $requirementTypes,
            mcpScopeAttribute: $mcpScopeAttribute,
            mcpScopeProperty: $mcpScopeProperty,
            mcpDescriptionAttribute: $mcpDescriptionAttribute,
            mcpDescriptionProperty: $mcpDescriptionProperty,
            mcpParamDescriptionAttribute: $mcpParamDescriptionAttribute,
            mcpParamDescriptionProperty: $mcpParamDescriptionProperty,
            typeAliases: $typeAliases,
            includes: $includes,
            routing: $routing,
            projectDir: $projectDir,
            routingEnv: $routingEnv,
            clearMissing: $clearMissing,
            audiences: $audiences,
            mcpHeaderArguments: $mcpHeaderArguments,
        );
    }

    public function isPreserveNull(string $shapeName, string $fieldName): bool
    {
        return \in_array($shapeName . '.' . $fieldName, $this->preserveNull, strict: true);
    }

    /**
     * @return list<string>
     */
    private static function preserveNullList(mixed $value): array
    {
        if (!is_array($value)) {
            throw new RuntimeException('TypeBridge config key "preserveNull" must be a list of "ShapeName.fieldName" strings.');
        }

        $result = [];
        $expectedIndex = 0;
        foreach ($value as $key => $entry) {
            if ($key !== $expectedIndex) {
                throw new RuntimeException('TypeBridge config key "preserveNull" must be a list (sequential integer keys starting at 0).');
            }
            ++$expectedIndex;

            if (!is_string($entry)) {
                throw new RuntimeException('TypeBridge config key "preserveNull" must contain only strings.');
            }

            if (1 !== preg_match('/^[A-Za-z_][A-Za-z0-9_]*\.[A-Za-z_][A-Za-z0-9_]*$/', $entry)) {
                throw new RuntimeException(\sprintf(
                    'TypeBridge config key "preserveNull" entry "%s" must match the format "ShapeName.fieldName".',
                    $entry,
                ));
            }

            $result[] = $entry;
        }

        return $result;
    }

    /**
     * A config key naming one of the project's attributes (`mcpScopeAttribute`,
     * `mcpDescriptionAttribute`, `mcpParamDescriptionAttribute`): a non-empty class name, or absent.
     */
    private static function attributeClassName(mixed $value, string $key): ?string
    {
        if (null === $value) {
            return null;
        }

        if (!is_string($value) || '' === $value) {
            throw new RuntimeException(\sprintf('TypeBridge config key "%s" must be an attribute class name.', $key));
        }

        return $value;
    }

    /**
     * A config key naming a property on one of those attributes. Naming a property on an
     * attribute that was never configured is a config mistake, not a no-op — silently ignoring
     * it would leave the values it points at uncollected.
     */
    private static function attributePropertyName(mixed $value, string $key, ?string $attribute, string $attributeKey): ?string
    {
        if (null === $value) {
            return null;
        }

        if (!is_string($value) || '' === $value) {
            throw new RuntimeException(\sprintf('TypeBridge config key "%s" must be a property name.', $key));
        }

        if (null === $attribute) {
            throw new RuntimeException(\sprintf('TypeBridge config key "%s" names a property on "%s", which is not set.', $key, $attributeKey));
        }

        return $value;
    }

    private static function routingPath(mixed $value, ?string $projectDir): ?string
    {
        if (null === $value) {
            return null;
        }

        if (!is_string($value) || '' === $value) {
            throw new RuntimeException('TypeBridge config key "routing" must be a routing entrypoint path relative to the config file (e.g. "config/routes.yaml").');
        }

        // The path is relative by design — a config file is committed, an absolute path is not
        // portable — so it means nothing without the directory it is relative to.
        if (null === $projectDir) {
            throw new RuntimeException('TypeBridge config key "routing" is relative to the config file, so the config must be loaded with fromFile() or fromArray() given a project directory.');
        }

        return $value;
    }

    /**
     * @return array<string, string>
     */
    private static function requirementTypesMap(mixed $value): array
    {
        if (!is_array($value)) {
            throw new RuntimeException('TypeBridge config key "requirementTypes" must be a map of requirement-regex => TS type.');
        }

        $result = [];
        foreach ($value as $regex => $tsType) {
            if (!is_string($regex) || !is_string($tsType)) {
                throw new RuntimeException('TypeBridge config key "requirementTypes" must map requirement-regex strings to TS type strings.');
            }
            $result[$regex] = $tsType;
        }

        return $result;
    }

    /**
     * Project-wide type aliases: name => TypeScript type. Declared here rather than as a
     * `@phpstan-type` on a class, so a shape can reference a primitive such as `UuidStr`
     * without every file importing it. PHPStan resolves the same names from its own
     * `parameters.typeAliases`; this key is what makes them exist for generation too.
     *
     * @return array<string, string>
     */
    private static function typeAliasesMap(mixed $value): array
    {
        if (!is_array($value)) {
            throw new RuntimeException('TypeBridge config key "typeAliases" must be a map of alias name => TS type.');
        }

        $result = [];
        foreach ($value as $name => $tsType) {
            if (!is_string($name) || !is_string($tsType)) {
                throw new RuntimeException('TypeBridge config key "typeAliases" must map alias-name strings to TS type strings.');
            }
            if (1 !== preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
                throw new RuntimeException(\sprintf('TypeBridge type alias "%s" is not a valid TypeScript identifier.', $name));
            }
            $result[$name] = $tsType;
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private static function stringKeyedArray(mixed $value, string $key): array
    {
        if (!is_array($value)) {
            throw new RuntimeException(\sprintf('TypeBridge config key "%s" must be an array.', $key));
        }

        $normalized = [];
        foreach ($value as $k => $v) {
            if (!is_string($k)) {
                throw new RuntimeException(\sprintf('TypeBridge config key "%s" must be a string-keyed array.', $key));
            }
            $normalized[$k] = $v;
        }

        return $normalized;
    }
}
