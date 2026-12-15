<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Mcp;

use BackedEnum;
use PTGS\TypeBridge\Config\Audiences;
use PTGS\TypeBridge\Config\IncludeConvention;
use PTGS\TypeBridge\Model\CollectedEndpointContract;
use PTGS\TypeBridge\Model\CollectedFormField;
use PTGS\TypeBridge\Model\CollectedInputReference;
use PTGS\TypeBridge\Model\CollectedPathParam;
use PTGS\TypeBridge\Model\FailedBlank;
use PTGS\TypeBridge\Parser\IdOfType;
use PTGS\TypeBridge\Parser\IntersectionType;
use PTGS\TypeBridge\Parser\ListType;
use PTGS\TypeBridge\Parser\LiteralType;
use PTGS\TypeBridge\Parser\MapType;
use PTGS\TypeBridge\Parser\NameRefType;
use PTGS\TypeBridge\Parser\NullableType;
use PTGS\TypeBridge\Parser\ParsedType;
use PTGS\TypeBridge\Parser\ScalarType;
use PTGS\TypeBridge\Parser\ShapeField;
use PTGS\TypeBridge\Parser\ShapeType;
use PTGS\TypeBridge\Parser\UnionType;
use PTGS\TypeBridge\Parser\ValueOfType;
use PTGS\TypeBridge\Support\AttributeText;
use PTGS\TypeBridge\Support\ClassNames;
use PTGS\TypeBridge\Support\HeldConstraints;
use PTGS\TypeBridge\Support\PhpFileClassLocator;
use PTGS\TypeBridge\Support\TypeScriptTypes;
use ReflectionProperty;
use RuntimeException;
use Throwable;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Count;
use Symfony\Component\Validator\Constraints\GreaterThan;
use Symfony\Component\Validator\Constraints\GreaterThanOrEqual;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\LessThan;
use Symfony\Component\Validator\Constraints\LessThanOrEqual;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Constraints\Regex;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use WeakMap;
use stdClass;

/**
 * Builds the MCP tool manifest (the `tools.json` structure) from collected endpoint contracts.
 * Only contracts carrying #[McpTool] (i.e. `->mcp !== null`) become tools.
 *
 * Each tool's `inputSchema` is a JSON Schema object assembled from the endpoint's path params,
 * query and body fields — the arguments an MCP client supplies. Whether an argument is required,
 * and which scalar it is, come from the request contract the input class declares (`_self`), the
 * same shape the generated TypeScript is typed from, so a tool and a typed client never disagree
 * about one endpoint; the form speaks only for what the contract does not say, and for the values a
 * choice field accepts, which only the built form knows. One exception: the body of a POST — a
 * request that makes something — and, where the application submits with `clearMissing` on, every
 * request's body and query require a field its constraints refuse blank (a NotBlank, a NotNull, a
 * Count — whatever refuses what its form makes of a value left out), since a contract the request
 * shares with an update declares every key optional, and a model would
 * otherwise learn what it can't leave out only from a 422. A body key the contract types `T|null` takes
 * null — an update's "clear this" — where `?T` is only ever left out. A key the contract declares as a scalar or
 * a shape (a record's id, or the fields to make one) is published as either (`anyOf`), though its form
 * shows only the shape. A compound field with no children, whose type reads the value sent whole, is
 * published as the shape its data class declares, since its form shows nothing. Each argument also carries what its
 * validation bounds it by (a number's range, a string's length, a list's size) and, when the
 * project configures a parameter-documentation attribute, the description on the property it
 * binds, and a string what it must look like (`pattern`) — from its route requirement or its Regex
 * constraint, when that reads the same in JSON Schema's regex dialect. The HTTP method + path tell the runtime how to call the API, and `query` (when there are
 * any) names the arguments it sends in the query string whatever the method — a POST can take
 * query parameters as well as a body; `title` is what a client shows the person, and `annotations`
 * are MCP's ToolAnnotations (`readOnlyHint` and `destructiveHint` from the tool's `effect`, and
 * `openWorldHint`), every one set from what #[McpTool] states; `openWorldReason` (when #[McpTool] gives one) says
 * what an open tool reaches outside, for the application's own reporting, and is no MCP field;
 * `scopes` (when the project
 * configures a scope attribute) names the auth scopes the calling token must hold, letting the
 * runtime filter or annotate tools the caller cannot use. `audience` (when the project configures
 * audiences) says whose clients the tool is for, by its path, so an application lists it only to
 * them. `headers` (when the tool takes any) maps each argument the application reads from a request
 * header to that header — `{"account_id": "X-Account"}` — the argument named first in its schema,
 * where a runtime reads it from and sends it in the header, not the path, query or body. (Response
 * output schemas are a later increment — MCP `outputSchema` is optional.)
 */
final class McpManifestBuilder
{
    /**
     * The largest whole number a JSON client writes exactly, 2^53 - 1: past it a JavaScript number
     * is one near it, and from 1e21 it is written in exponent form (`1e+21`), which a route's digits
     * refuse — the path a client builds of it is a 404.
     */
    private const int LARGEST_EXACT_INTEGER = 9007199254740991;

    /**
     * The bounds where the tighter of two is the larger value; for the rest it is the smaller.
     */
    private const array LOWER_BOUNDS = ['minimum', 'exclusiveMinimum', 'minLength', 'minItems'];

    /**
     * A route requirement written as taking every whole number from 0 (`\d+`, `[0-9]+`) or 1
     * (`[1-9]\d*`, `[1-9][0-9]*`) up, perhaps signed (`-?`).
     */
    private const string WHOLE_NUMBERS = <<<'REGEX'
        {^(?<sign>-\?)?(?:(?<from0>(?:\\d|\[0-9\])\+)|\[1-9\](?:\\d|\[0-9\])\*)$}D
        REGEX;

    /**
     * What a field's blank value is asked of: Symfony's own validator.
     */
    private ?ValidatorInterface $validator = null;

    /** @var WeakMap<CollectedFormField, bool>|null by field, whether its blank value is refused: asked once */
    private ?WeakMap $blankRefused = null;

    /**
     * The tool being built's forms that nest themselves (a step's steps), by how each is built
     * ({@see CollectedFormField::$key}): the name each is defined under in its `$defs`, which every
     * place it nests refers to.
     *
     * @var array<string, string>
     */
    private array $defNames = [];

    /** @var array<string, array<string, mixed>> the tool being built's `$defs`, by name */
    private array $defs = [];

    /**
     * @param IncludeConvention  $includes          whose `query` parameters every tool with a response body takes
     * @param AttributeText|null $paramDescriptions the project's parameter-documentation attribute, read off
     *                                              the data-class property each argument binds
     * @param array<string, string> $typeAliases    the project-wide aliases, name => TypeScript: a key
     *                                              typed with one is the JSON type its TypeScript is, where
     *                                              that is a primitive
     * @param bool                  $clearMissing   whether a request's forms, its body's and its query's, are
     *                                              submitted with Symfony's `clearMissing` on, so a field left
     *                                              out is submitted blank, whatever the method
     *                                              ({@see \PTGS\TypeBridge\Config\TypeBridgeConfig::$clearMissing})
     * @param Audiences             $audiences      who each tool is for, by its path: none configured, a
     *                                              tool says none
     */
    public function __construct(
        private readonly IncludeConvention $includes = new IncludeConvention(),
        private readonly ?AttributeText $paramDescriptions = null,
        private readonly array $typeAliases = [],
        private readonly bool $clearMissing = false,
        private readonly Audiences $audiences = new Audiences(),
    ) {}

    /**
     * @param array<string, list<CollectedEndpointContract>> $contractsByDomain
     *
     * @return array{tools: list<array<string, mixed>>}
     */
    public function build(array $contractsByDomain): array
    {
        $tools = [];
        foreach ($contractsByDomain as $contracts) {
            foreach ($contracts as $contract) {
                if (null === $contract->mcp) {
                    continue;
                }
                // A tool the application doesn't serve where it is deployed, or whose arguments can't
                // be read, is no tool to publish.
                $refused = $contract->mcp->unserved ?? $contract->mcp->unreadable;
                if (null !== $refused) {
                    throw new RuntimeException($refused);
                }

                $tools[] = $this->tool($contract);
            }
        }

        usort($tools, static function (array $left, array $right): int {
            $leftName = $left['name'];
            $rightName = $right['name'];

            return (\is_string($leftName) ? $leftName : '') <=> (\is_string($rightName) ? $rightName : '');
        });

        return ['tools' => $tools];
    }

    /**
     * @return array<string, mixed>
     */
    private function tool(CollectedEndpointContract $contract): array
    {
        $mcp = $contract->mcp;
        \assert(null !== $mcp);

        $tool = ['name' => $mcp->name];
        if ($this->audiences->configured()) {
            $tool['audience'] = $this->audiences->of($mcp->httpPath) ?? throw new RuntimeException(\sprintf(
                'The MCP tool %s is served at %s, which no audience\'s path prefix claims (%s): say whose clients it is for in the `audiences` config.',
                $mcp->name,
                $mcp->httpPath,
                implode(', ', array_map(static fn (string $name, string $prefix): string => $name . ' ' . $prefix, array_keys($this->audiences->prefixes), $this->audiences->prefixes)),
            ));
        }
        $tool['title'] = $mcp->title;
        $tool['description'] = $mcp->description;
        $tool['method'] = $mcp->httpMethod;
        $tool['path'] = $mcp->httpPath;
        // MCP's own ToolAnnotations, with the read-only, destructive and open-world hints always set:
        // a runtime passes them through untouched, and a client never falls back to a spec default
        // for any of the three.
        $tool['annotations'] = [
            'readOnlyHint' => $mcp->effect->isReadOnly(),
            'destructiveHint' => $mcp->effect->isDestructive(),
            'openWorldHint' => $mcp->openWorld,
        ];
        // For the application's own reporting on its open tools. It is no MCP field, so a runtime has
        // no reason to forward it to an MCP client; it means nothing on a closed tool.
        if ($mcp->openWorld && null !== $mcp->openWorldReason) {
            $tool['openWorldReason'] = $mcp->openWorldReason;
        }
        if ([] !== $mcp->scopes) {
            $tool['scopes'] = $mcp->scopes;
        }
        ['schema' => $tool['inputSchema'], 'query' => $query, 'headers' => $headers] = $this->arguments($contract, $mcp->httpMethod);
        if ([] !== $query) {
            $tool['query'] = $query;
        }
        if ([] !== $headers) {
            $tool['headers'] = $headers;
        }

        return $tool;
    }

    /**
     * The include query parameters this tool takes: all of them when its response has a body to
     * shape, none otherwise.
     *
     * @return array<string, string>
     */
    private function includeQuery(CollectedEndpointContract $contract): array
    {
        return $contract->hasSuccessBody() ? $this->includes->query : [];
    }

    /**
     * The tool's arguments: its input schema, those of them it sends in the query string, and those
     * it sends in a header, with the header each goes in. Each argument goes to one place, as the
     * manifest tells a client to send it: the path where it names a path param, a header where
     * `headers` names one, the query string where `query` lists it, the body otherwise.
     *
     * @return array{schema: array<string, mixed>, query: list<string>, headers: array<string, string>}
     */
    private function arguments(CollectedEndpointContract $contract, string $httpMethod): array
    {
        $this->defNames = [];
        $this->defs = [];
        $properties = [];
        $required = [];
        $includes = $this->includeQuery($contract);
        $inQuery = [];

        // By name, the place its argument goes to, once one does.
        $taken = [];
        $request = $contract->request;
        if (null !== $request) {
            foreach ($request->pathParams ?? [] as $param) {
                $routed = null === $param->requirement ? null : PortableRegex::routePattern($param->requirement, $param->utf8);
                // A path segment is always required. A string's route requirement says what it must
                // look like, so a model learns a ticket is `SO-12` before the router's 404.
                $properties[$param->name] = 'number' === $param->schemaType() && null !== $param->requirement
                    ? self::numberHeldTo($param->requirement, $routed)
                    : ['type' => $param->schemaType()];
                if ('string' === $param->schemaType() && null !== $routed) {
                    $properties[$param->name]['pattern'] = $routed;
                }
                $required[] = $param->name;
                $taken[$param->name] = '{' . $param->name . '}';
            }

            $query = [];
            $queryRequired = [];
            $queryRefused = [];
            $body = [];
            $bodyRequired = [];
            $bodyRefused = [];
            // With `clearMissing` on, a field left out is submitted blank — `$form->submit($data)`
            // submits a query and a body so, whatever the method — and so required where that is
            // refused. With it off it isn't submitted, and is held to what its new object holds:
            // a query's filter object is new on every request, a body's only on a POST.
            $this->addFields($request->query, $query, $queryRequired, $queryRefused, makes: true);
            $this->defineRoot($request->query, json: false, makes: true);
            $bodyMakes = $this->clearMissing || 'POST' === strtoupper($httpMethod);
            $this->addFields($request->body, $body, $bodyRequired, $bodyRefused, makes: $bodyMakes, json: true);
            $this->defineRoot($request->body, json: true, makes: $bodyMakes);
            $inQuery = self::place($contract, 'query', $query, $queryRequired, $queryRefused, $properties, $required, $taken);
            foreach ([...$inQuery, ...array_keys($includes)] as $name) {
                $taken[$name] ??= 'the query parameter ' . $name;
            }
            self::place($contract, 'body', $body, $bodyRequired, $bodyRefused, $properties, $required, $taken);
        }

        foreach ($includes as $name => $description) {
            $properties[$name] ??= ['type' => 'string', 'description' => $description];
        }

        // An argument read from a header names the record the rest act on, so it comes first.
        $headerProperties = [];
        $headerRequired = [];
        $headers = [];
        foreach ($contract->mcp->headers ?? [] as $argument) {
            if (isset($properties[$argument->name])) {
                throw new RuntimeException(\sprintf(
                    'The MCP tool %s takes "%s" from the header %s, and another of its arguments has that name: rename one of them.',
                    $contract->mcp->name ?? $contract->name,
                    $argument->name,
                    $argument->header,
                ));
            }
            $headerProperties[$argument->name] = [
                'type' => 'string',
                ...(null === $argument->format ? [] : ['format' => $argument->format]),
                'description' => $argument->description,
            ];
            if ($argument->required) {
                $headerRequired[] = $argument->name;
            }
            $headers[$argument->name] = $argument->header;
        }
        // A union, not a spread: a property named by a number keeps its name.
        $properties = $headerProperties + $properties;
        $required = [...$headerRequired, ...$required];

        // An endpoint with no inputs is a bare `{type: object}`: an empty PHP array would
        // encode as a JSON array, and JSON Schema requires `properties` to be an object.
        $schema = ['type' => 'object'];
        if ([] !== $properties) {
            $schema['properties'] = self::properties($properties);
        }
        if ([] !== $required) {
            // Each name once, as the meta-schema holds `required` to: each argument goes to one place.
            $schema['required'] = $required;
        }
        if ([] !== $this->defs) {
            $schema['$defs'] = $this->defs;
        }

        // A name a path param takes is the path's.
        $path = array_keys(array_filter($taken, static fn (string $place): bool => str_starts_with($place, '{')));

        return [
            'schema' => $schema,
            'query' => array_values(array_diff(array_unique([...$inQuery, ...array_keys($includes)]), $path)),
            'headers' => $headers,
        ];
    }

    /**
     * The fields as arguments, each with the key its contract declares: its own, or for an input
     * extending a shape (`Base & array{…}`), one it inherits, read where that shape is declared, the
     * two read as the intersection reads them ({@see CollectedInputReference::keys()}).
     *
     * @param array<array-key, array<string, mixed>> $properties
     * @param list<string>         $required
     * @param list<string>         $refused    those the server refuses left out: ones `$makes` holds to it
     * @param bool                 $makes      whether a field left out is held to what refuses it: one
     *                                         submitted blank with `clearMissing` on, or a POST body's,
     *                                         which makes something, so one its constraints refuse blank
     *                                         is one it can't go without
     * @param bool                 $json       whether the fields are sent as JSON (a body), which can carry a
     *                                         null; a query string cannot
     */
    private function addFields(?CollectedInputReference $reference, array &$properties, array &$required, array &$refused, bool $makes = false, bool $json = false): void
    {
        if (null === $reference) {
            return;
        }

        $declared = self::shapeKeys($reference->keys());
        foreach ($reference->fields as $field) {
            $key = $declared[$field->name] ?? null;
            $properties[$field->name] = $this->fieldSchema($field, $key?->type, $json, $makes);
            if ($json && $this->takesNull($key, $field)) {
                $properties[$field->name] = self::withNull($properties[$field->name]);
            }
            $refusedLeftOut = $makes && $this->refusesLeftOut($field, body: $json);
            if ($refusedLeftOut) {
                $refused[] = $field->name;
            }
            if ($refusedLeftOut || $this->isRequired($field, $key, inQuery: !$json)) {
                $required[] = $field->name;
            }
        }
    }

    /**
     * Whether a submitted value is refused blank or missing. A field left out, sent as null or sent
     * blank reaches validation as its form makes it ({@see CollectedFormField::$blankValue}) — null,
     * '', an empty list, an unticked box — and whether that is refused is its constraints' to say,
     * asked of Symfony's validator: a NotNull refuses a null and lets '' through, a NotBlank refuses
     * an empty list though it allows a null, a Count or a Length refuses too few.
     */
    private function refusesBlank(CollectedFormField $field): bool
    {
        $this->blankRefused ??= new WeakMap();

        return $this->blankRefused[$field] ??= $this->refusesSubmittedBlank($field, onData: true);
    }

    /**
     * Whether the field submitted blank is refused: its blank against what holds of it — its own
     * `constraints` option always, its property's only on an object that is there to validate
     * (`$onData`) — and, for an embedded form, each of its fields submitted blank in turn, which
     * Symfony does whether the form is required or not. Their properties' constraints hold only on
     * the object the form makes of nothing, and only where it cascades, which their
     * {@see CollectedFormField::$constraints} say.
     */
    private function refusesSubmittedBlank(CollectedFormField $field, bool $onData): bool
    {
        if ($this->refusesBlankValue($onData ? $field->constraints : $field->formConstraints, $field->blankValue)) {
            return true;
        }
        $made = \is_object($field->blankValue) && !$field->blankValue instanceof FailedBlank;

        return $field->compound && array_any($field->children, fn (CollectedFormField $child): bool => $this->refusesSubmittedBlank($child, $onData && $made));
    }

    /**
     * Whether the field left out of a request that makes its object anew is refused. With
     * `clearMissing` on — Symfony's default — it is submitted blank ({@see self::refusesBlank()}).
     * With it off it isn't submitted at all: none of its form's own constraints runs, and its
     * property keeps what a new object holds there, which only the property's constraints are asked
     * of. Symfony checks nothing else of it, so an application submitting a body that way refuses a
     * create missing a field it can't go without itself, as clearMissing on would have: one whose own
     * `constraints` hold a NotBlank or a NotNull at their top, in any group
     * ({@see CollectedFormField::$refusedMissing}). A body's field carrying one is refused too; a
     * query's isn't.
     */
    private function refusesLeftOut(CollectedFormField $field, bool $body): bool
    {
        if ($this->clearMissing) {
            return $this->refusesBlank($field);
        }

        return $this->refuses($field->heldConstraints, $field->initialValue)
            || ($body && $field->refusedMissing);
    }

    /**
     * Whether a blank reaching validation as the value is refused: one the form can't make a value
     * of ({@see FailedBlank}) always is; any other where a constraint refuses it.
     *
     * @param list<Constraint> $constraints
     */
    private function refusesBlankValue(array $constraints, mixed $value): bool
    {
        return $value instanceof FailedBlank || $this->refuses($constraints, $value);
    }

    /**
     * Whether any of the constraints refuses the value, nested ones included. One that can't be asked
     * of the value alone — it reads the object the value is on, or its validator is a service the
     * builder has none of — says nothing here.
     *
     * @param list<Constraint> $constraints
     */
    private function refuses(array $constraints, mixed $value): bool
    {
        $this->validator ??= Validation::createValidator();
        foreach ($constraints as $constraint) {
            try {
                if (\count($this->validator->validate($value, $constraint)) > 0) {
                    return true;
                }
            } catch (Throwable) {
                continue;
            }
        }

        return false;
    }

    /**
     * Whether the key takes null as a value: the contract admits a null that is sent and means
     * something — an update's "clear this" — and its form and validation do not refuse it.
     */
    private function takesNull(?ShapeField $key, CollectedFormField $field): bool
    {
        if (null === $key || !ShapeField::admitsNull($key->type)) {
            return false;
        }

        // An embedded form is never set to null: Symfony submits a compound form's children, and a
        // null sent for the form is an empty array that clears each of them — a 422 from a child's
        // NotBlank, or a record of nulls. A list's null is an empty list, which does clear it; and
        // a form that takes a record's id as well (`string|array{…}|null`) reads what is sent
        // itself, before it is submitted, so its null is the "none" it declares — submitting none
        // of its fields, so only what the field itself is held to can refuse it.
        if ($field->compound && [] !== $field->children) {
            return [] !== $this->declaredScalars($key->type) && !$this->refuses($field->constraints, null);
        }

        // A contract one create and one update share says `string|null`; a NotNull, or a NotBlank
        // that does not allow null, still refuses it with a 422.
        return !$this->refusesBlank($field);
    }

    /**
     * The schema with null among what it accepts: a `null` type beside its own (as a type list, or
     * in `anyOf` where it has no type of its own), and in its `enum` when it lists its values, which
     * would refuse null otherwise. One that accepts null already is as it was.
     *
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private static function withNull(array $schema): array
    {
        if (!isset($schema['type']) && isset($schema['anyOf']) && \is_array($schema['anyOf'])) {
            if (!\in_array(['type' => 'null'], $schema['anyOf'], true)) {
                $schema['anyOf'][] = ['type' => 'null'];
            }

            return $schema;
        }

        if (isset($schema['type']) && \is_string($schema['type'])) {
            $schema['type'] = [$schema['type'], 'null'];
        }
        if (isset($schema['enum']) && \is_array($schema['enum']) && !\in_array(null, $schema['enum'], true)) {
            $schema['enum'][] = null;
        }

        return $schema;
    }

    /**
     * A key the contract declares is required exactly when the contract says so: `name: string`
     * is, `name?: string` is not.
     *
     * The form's own `required` option cannot answer this. It defaults to true and nothing
     * enforces it on a submitted request, so a filter form that never mentions it would publish
     * every filter as mandatory, and a model could not list anything without inventing a value
     * for each. It is the fallback for a field the contract does not declare.
     */
    private function isRequired(CollectedFormField $field, ?ShapeField $key, bool $inQuery): bool
    {
        return null === $key ? $field->required : !$key->mayBeLeftOut($inQuery);
    }

    /**
     * The field's schema, with what its validation bounds it by and what its property says it is.
     *
     * @param ParsedType|null $declared the type the request contract gives this field, if it names it
     * @param bool            $json     whether it is sent as JSON, which can carry a null
     * @param bool            $makes    whether the request makes something, so a field nested in it that
     *                                  its constraints refuse blank is one it can't go without
     *
     * @return array<string, mixed>
     */
    private function fieldSchema(CollectedFormField $field, ?ParsedType $declared = null, bool $json = false, bool $makes = false): array
    {
        $schema = $this->valueSchema($field, $declared, $json, $makes);
        $always = HeldConstraints::always($field->constraints);
        $bounds = $this->bounds($always, $schema['type']);
        $pattern = $this->patternOf($field, $schema['type'], $always);
        if (isset($pattern['minLength'])) {
            $bounds['minLength'] = max($bounds['minLength'] ?? 0, $pattern['minLength']);
            unset($pattern['minLength']);
        }
        // `""` is submitted as the field's blank: where that is refused, at least one character —
        // unless its pattern refuses `""` already (it is given one where it doesn't), or its value is
        // one of its choices.
        if ('string' === $schema['type'] && null === $field->choiceValues && !isset($pattern['pattern']) && $this->refusesBlank($field)) {
            $bounds['minLength'] = max($bounds['minLength'] ?? 0, 1);
        }
        // `[]` is submitted as the list's blank: where that is refused — a NotBlank on a collection
        // or a multiple choice — at least one item.
        if ('array' === $schema['type'] && $this->refusesBlank($field)) {
            $bounds['minItems'] = max($bounds['minItems'] ?? 0, 1);
        }
        // A blank the server takes is submitted null, which a Length skips: its minimum holds the
        // values that aren't blank.
        if ('string' === $schema['type'] && ($bounds['minLength'] ?? 0) > 0 && !$this->refusesBlank($field)) {
            $minimum = $bounds['minLength'];
            unset($bounds['minLength']);
            $bounds = ['anyOf' => [['maxLength' => 0], ['minLength' => $minimum]], ...$bounds];
        }
        $schema = [...$schema, ...$bounds, ...$pattern];

        // A key that takes a record's id or the fields to make one (`string|array{name: string}`)
        // is a compound form with a scalar the form lifts out before submit; the form shows only the
        // object, the contract both. Published as either, or a model could never send the id.
        $alternatives = 'object' === $schema['type'] ? $this->declaredScalars($declared) : [];
        if ([] !== $alternatives) {
            $schema = ['anyOf' => [...array_map(static fn (string $type): array => ['type' => $type], $alternatives), $schema]];
        }

        if (null !== $description = $this->description($field)) {
            $schema['description'] = $description;
        }

        return $schema;
    }

    /**
     * @param ParsedType|null $declared the type the request contract gives this field, if it names it
     *
     * @return array{type: string, ...<string, mixed>}
     */
    private function valueSchema(CollectedFormField $field, ?ParsedType $declared, bool $json = false, bool $makes = false): array
    {
        // A collection is compound too, but its shape is its entry's, repeated.
        if (null !== $field->entryTypeClass) {
            return ['type' => 'array', 'items' => $this->entrySchema($field, self::listItem($declared), $json, $makes)];
        }

        // A choice field takes one of a known set, and a model has no other way to learn them: the
        // values go in the schema, so a wrong one is refused by the client rather than by a 422 the
        // model has to guess its way out of. `multiple` means a list of them (a status filter).
        //
        // They are the form's own values, what it reads a submitted one as, so they are strings
        // whatever the contract declares the key as: an int-backed enum's form reads 1 as "1".
        if (null !== $field->choiceValues && [] !== $field->choiceValues) {
            $leaf = ['type' => 'string', 'enum' => $field->choiceValues];

            return $field->multiple ? ['type' => 'array', 'items' => $leaf] : $leaf;
        }
        // One whose choices are loaded later — an EntityType's — still takes a list of the values it
        // reads, strings as the form reads them.
        if ($field->multiple) {
            return ['type' => 'array', 'items' => ['type' => 'string']];
        }

        // Its fields held to the keys its key's type declares: its data class's own, where it names
        // the class, read where the contract is.
        if ($field->compound && [] !== $field->children) {
            $schema = $this->objectSchema($field->children, self::shapeKeys($declared), $json, $makes);
            // One a collection under it nests is defined as written here, for that collection's
            // entries to refer to; it stays written out here, where its key may take null.
            if (null !== $field->key && isset($this->defNames[$field->key])) {
                $this->defs[$this->defNames[$field->key]] ??= $schema;
            }

            return $schema;
        }

        // A compound field with no children reads what is sent whole, so its form says nothing of
        // what it takes: the shape its data class declares does, where every part of it can be said;
        // an object, where some can't.
        if (null !== $field->contract) {
            return $this->shapeSchema($field->contract, $json) ?? ['type' => 'object'];
        }

        return $this->literalSchema($declared, $field->transformsValue) ?? ['type' => $this->declaredScalar($declared) ?? $this->scalarType($field)];
    }

    /**
     * A value declared as literals of one JSON type — written out, or a project-wide alias of them —
     * as those values, typed, as a shape's key takes them; null for any other, or for one the form
     * reads through a transformer, whose result the literals describe.
     *
     * @return array{type: string, enum: list<mixed>}|null
     */
    private function literalSchema(?ParsedType $declared, bool $transformed): ?array
    {
        $declared = self::unwrapped($declared);
        $values = null === $declared || $transformed ? null : $this->typeSchema($declared)['enum'] ?? null;
        if (!\is_array($values)) {
            return null;
        }
        $types = [];
        foreach ($values as $value) {
            // What typeSchema() lists: literals and an enum's values.
            \assert(\is_scalar($value));
            $types[TypeScriptTypes::jsonTypeOf($value)] = true;
        }

        return 1 === \count($types) ? ['type' => (string) array_key_first($types), 'enum' => array_values($values)] : null;
    }

    /**
     * The JSON Schema types of the scalars in a union the contract declares (`string|array{…}` ->
     * `['string']`); none when it declares no union.
     *
     * @return list<string>
     */
    private function declaredScalars(?ParsedType $declared): array
    {
        // `?Alias` of an alias of `T|null` is a nullable of a nullable: its scalar is what both wrap.
        $declared = self::unwrapped($declared);
        if (!$declared instanceof UnionType) {
            return [];
        }

        $types = [];
        foreach ($declared->types as $member) {
            $type = $this->declaredScalar($member);
            if (null !== $type) {
                $types[] = $type;
            }
        }

        return array_values(array_unique($types));
    }

    /**
     * A declared shape as JSON Schema, or null when any part of it names a type stated elsewhere
     * (an alias, a generic, a class constant) that the builder cannot read here.
     *
     * @return array{type: 'object', properties?: array<array-key, array<string, mixed>>|stdClass, required?: list<string>}|null
     */
    private function shapeSchema(ShapeType $shape, bool $json = false): ?array
    {
        $properties = [];
        $required = [];
        foreach ($shape->fields as $key) {
            $schema = $this->typeSchema($key->type, $json);
            if (null === $schema) {
                return null;
            }

            $properties[$key->name] = $schema;
            if (!$key->mayBeLeftOut(inQuery: !$json)) {
                $required[] = $key->name;
            }
        }

        $schema = ['type' => 'object'];
        if ([] !== $properties) {
            $schema['properties'] = self::properties($properties);
        }
        if ([] !== $required) {
            $schema['required'] = $required;
        }

        return $schema;
    }

    /**
     * A declared type as JSON Schema. Sent as JSON, a `T|null` takes null beside its type — a key
     * inside a shape is cleared as much as one at the top — where `?T` is a key only left out; in a
     * query string, which cannot carry a null, neither does.
     *
     * @return array<string, mixed>|null
     */
    private function typeSchema(ParsedType $type, bool $json = false): ?array
    {
        if ($type instanceof NullableType) {
            $inner = $this->typeSchema($type->inner, $json);

            return null !== $inner && $json && !$type->optional ? self::withNull($inner) : $inner;
        }

        $scalar = $this->declaredScalar($type);
        if (null !== $scalar) {
            return ['type' => $scalar];
        }

        if ($type instanceof ListType || $type instanceof MapType) {
            $items = $this->typeSchema($type instanceof ListType ? $type->inner : $type->value, $json);
            if (null === $items) {
                return null;
            }

            if ($type instanceof ListType) {
                return ['type' => 'array', 'items' => $items];
            }
            $object = ['type' => 'object', 'additionalProperties' => $items];

            // A JSON list decodes to the array its 0..n keys key: one an int may key takes it too.
            return $this->keyTakesList($type->key) ? ['anyOf' => [$object, ['type' => 'array', 'items' => $items]]] : $object;
        }

        return match (true) {
            // A null is a value JSON carries; a query string carries none.
            ScalarType::isNull($type) => $json ? ['type' => 'null'] : null,
            $type instanceof ShapeType => $this->shapeSchema($type, $json),
            $type instanceof UnionType => $this->unionSchema($type, $json),
            $type instanceof LiteralType => ['enum' => [$type->value]],
            // An enum's ids are its own to say and can't be read statically; that it is a string can.
            $type instanceof IdOfType => ['type' => 'string'],
            // A backed enum's values are what it takes.
            $type instanceof ValueOfType => PhpFileClassLocator::loadsEnum($type->enumClass) && is_subclass_of($type->enumClass, BackedEnum::class)
                ? ['enum' => array_map(static fn (BackedEnum $case): int|string => $case->value, $type->enumClass::cases())]
                : null,
            $type instanceof NameRefType && null === $type->class => $this->configAliasSchema($type->name),
            default => null,
        };
    }

    /**
     * Whether every int may key a map, so a list is the map too, as the server decodes one — its
     * keys 0..n: an int's key, a float's — keyed as the int it truncates to — any key's, a
     * project-wide alias's whose TypeScript is a number or every key, a union with one of them in
     * it. Not a literal's, an enum's values or ids, which take only some of those ints, if any: the
     * TypeScript is a Record of them, which no list is. A name the builder can't read here may be
     * either, so it may be an int.
     */
    private function keyTakesList(ParsedType $key): bool
    {
        return match (true) {
            $key instanceof UnionType => array_any($key->types, $this->keyTakesList(...)),
            $key instanceof ScalarType => \in_array($key->base(), ['int', 'float', 'numeric', 'array-key'], true),
            $key instanceof LiteralType, $key instanceof ValueOfType, $key instanceof IdOfType => false,
            $key instanceof NameRefType && null === $key->class => !isset($this->typeAliases[$key->name])
                || \in_array(TypeScriptTypes::keyKind($key->name, $this->typeAliases), ['number', 'any'], true),
            default => true,
        };
    }

    /**
     * A project-wide alias as the JSON Schema its TypeScript is ({@see TypeScriptTypes::jsonSchema()}):
     * a type, literals' values or a union of them, a null among them left to what reads it; null
     * where it is anything else, or no such alias.
     *
     * @return array<string, mixed>|null
     */
    private function configAliasSchema(string $name): ?array
    {
        return isset($this->typeAliases[$name]) ? TypeScriptTypes::jsonSchema($name, $this->typeAliases) : null;
    }

    /**
     * A union of literals is the values it allows; anything else is either of its members. A `null`
     * member is a value sent as JSON, added as {@see self::withNull()} adds it; in a query string,
     * which cannot carry one, it is dropped.
     *
     * @return array<string, mixed>|null
     */
    private function unionSchema(UnionType $union, bool $json = false): ?array
    {
        $members = [];
        $values = [];
        $null = false;
        foreach ($union->types as $member) {
            if (ScalarType::isNull($member)) {
                $null = true;

                continue;
            }

            $schema = $this->typeSchema($member, $json);
            if (null === $schema) {
                return null;
            }
            $members[] = $schema;
            // Each value once, told apart as JSON tells them: '1' and 1, true and 1, are two.
            if ($member instanceof LiteralType && !\in_array($member->value, $values, true)) {
                $values[] = $member->value;
            }
        }

        // Nothing but nulls is a null, as one alone is.
        if ([] === $members) {
            return $this->typeSchema(new ScalarType('null'), $json);
        }
        if (array_all($union->types, static fn (ParsedType $member): bool => $member instanceof LiteralType || ScalarType::isNull($member))) {
            $schema = ['enum' => $values];
        } else {
            $schema = 1 === \count($members) ? $members[0] : ['anyOf' => $members];
        }

        return $json && $null ? self::withNull($schema) : $schema;
    }

    /**
     * The JSON Schema type of a scalar the contract declares. A form type's name is a guess at
     * this (a CheckboxType binds a boolean and says so nowhere in its name); the contract states it.
     */
    private function declaredScalar(?ParsedType $declared): ?string
    {
        $declared = self::unwrapped($declared);
        // A project-wide alias is the JSON type its TypeScript is, where it is one.
        if ($declared instanceof NameRefType && null === $declared->class) {
            $type = $this->configAliasSchema($declared->name)['type'] ?? null;

            return \is_string($type) ? $type : null;
        }
        if (!$declared instanceof ScalarType) {
            return null;
        }

        return match ($declared->base()) {
            'string' => 'string',
            'int' => 'integer',
            'float' => 'number',
            'bool' => 'boolean',
            default => null,
        };
    }

    /**
     * A collection's entry: its type — the scalar the contract declares it, as for a field, its form
     * type's name a guess at it otherwise — or for a compound entry its fields, each taking null,
     * sent as JSON, where the entry's declared shape types it `T|null`.
     *
     * @param ParsedType|null $item the type the contract gives an entry (`list<T>`'s T), if it does
     *
     * @return array<string, mixed>
     */
    private function entrySchema(CollectedFormField $field, ?ParsedType $item = null, bool $json = false, bool $makes = false): array
    {
        // An entry that is a form being read above it — a step's steps — is that form, defined once.
        if ($field->entryRecurses) {
            \assert(null !== $field->entryKey && null !== $field->entryTypeClass);

            return $this->reference($field->entryKey, $field->entryDataClass ?? $field->entryTypeClass);
        }

        // An entry its type reads whole is the shape the list declares of it — an object, where its
        // class's shape can't be said here, and its type is a form of fields. One that isn't — a file
        // input, a scalar type with a data class — is the value it reads.
        $shape = self::declaredShape($item);
        if ([] === $field->entryChildren && (null !== $shape || ($field->entryCompound && null !== $field->entryDataClass))) {
            return (null === $shape ? null : $this->shapeSchema($shape, $json)) ?? ['type' => 'object'];
        }

        if ([] === $field->entryChildren) {
            \assert(null !== $field->entryTypeClass);
            $schema = $this->literalSchema($item, $field->entryTransformsValue) ?? ['type' => $this->declaredScalar($item) ?? $this->scalarTypeOf($field->entryTypeClass)];
            // `""` sent for an entry is submitted as its blank: where that is refused, as a field's is,
            // at least one character.
            if ('string' === $schema['type'] && $this->refusesBlankValue($field->entryConstraints, $field->entryBlankValue)) {
                return [...$schema, 'minLength' => 1];
            }

            // An entry takes null where its contract admits one and nothing it is held to refuses it,
            // as the entry reaches validation: null, '' where its options keep a blank a string,
            // false for a checkbox.
            return $json && null !== $item && ShapeField::admitsNull($item) && !$this->refusesBlankValue($field->entryConstraints, $field->entryBlankValue)
                ? self::withNull($schema)
                : $schema;
        }

        $schema = $this->objectSchema($field->entryChildren, self::shapeKeys($item), $json, $makes);

        return null === $field->entryKey ? $schema : $this->defined($field->entryKey, $schema);
    }

    /**
     * Where a form that nests itself is defined: its name in the tool's `$defs`, given it the first
     * time anything refers to it — its data class's short name, which its TypeScript is named for,
     * else its type's — then numbered, where another form has the name.
     *
     * @param string $key   how the form is built ({@see CollectedFormField::$key})
     * @param string $class its data class, else its type
     *
     * @return array{'$ref': string}
     */
    private function reference(string $key, string $class): array
    {
        if (!isset($this->defNames[$key])) {
            $short = substr(strrchr('\\' . $class, '\\') ?: '', 1);
            $name = $short;
            for ($n = 2; \in_array($name, $this->defNames, true); ++$n) {
                $name = $short . $n;
            }
            $this->defNames[$key] = $name;
        }

        return ['$ref' => '#/$defs/' . $this->defNames[$key]];
    }

    /**
     * A compound entry's schema, or, where it nests itself and so is referred to, a reference to its
     * definition — the first schema read of it.
     *
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private function defined(string $key, array $schema): array
    {
        if (!isset($this->defNames[$key])) {
            return $schema;
        }
        $this->defs[$this->defNames[$key]] ??= $schema;

        return ['$ref' => '#/$defs/' . $this->defNames[$key]];
    }

    /**
     * A query or body form that nests its own type (a tree whose children are trees) is defined too:
     * its fields as an object, as a nested entry of it is read, for each place it nests to refer to.
     */
    private function defineRoot(?CollectedInputReference $input, bool $json, bool $makes): void
    {
        if (null === $input?->formKey || !isset($this->defNames[$input->formKey]) || isset($this->defs[$this->defNames[$input->formKey]])) {
            return;
        }

        $this->defs[$this->defNames[$input->formKey]] = $this->objectSchema($input->fields, self::shapeKeys($input->keys()), $json, $makes);
    }

    /**
     * A compound form as an object: each field with the type its declared key gives it and, sent as
     * JSON, null where that key takes one; required as at the top — where its key says so, or the
     * form where it declares none, or where a request that makes something can't go without it.
     *
     * @param list<CollectedFormField> $children
     * @param array<string, ShapeField> $keys the keys the compound's declared shape names
     *
     * @return array{type: 'object', properties: array<array-key, array<string, mixed>>|stdClass, required?: list<string>}
     */
    private function objectSchema(array $children, array $keys, bool $json, bool $makes): array
    {
        $properties = [];
        $required = [];
        foreach ($children as $child) {
            $key = $keys[$child->name] ?? null;
            $schema = $this->fieldSchema($child, $key?->type, $json, $makes);
            $properties[$child->name] = $json && $this->takesNull($key, $child) ? self::withNull($schema) : $schema;
            if ($this->isRequired($child, $key, inQuery: !$json) || ($makes && $this->refusesLeftOut($child, body: $json))) {
                $required[] = $child->name;
            }
        }

        $schema = ['type' => 'object', 'properties' => self::properties($properties)];
        if ([] !== $required) {
            $schema['required'] = $required;
        }

        return $schema;
    }

    /**
     * A number path segment as what its requirement lets the router match. One written as taking
     * every whole number from 0 (`\d+`, `[0-9]+`) or 1 (`[1-9]\d*`) up is an integer of at least that;
     * signed (`-?\d+`), one of any — each one a JSON client writes digit for digit
     * ({@see self::LARGEST_EXACT_INTEGER}). Read off how it is written: no sample of values shows there is no
     * gap — `\d*[0-46-9]` takes every one a sample would try, and not 5. Any other (`\d{1,4}`,
     * `[2-9]\d*`, a decimal, which a client may write in exponent form) is the string the router
     * matches, its pattern saying which, so a tool sends no number the router answers 404 to — or a
     * number, where its pattern can't be carried over, a `%…%` placeholder's included.
     *
     * @param string|null $routed the requirement as a pattern of the whole segment, where it reads
     *                            alike ({@see PortableRegex::routePattern()})
     *
     * @return array{type: 'integer'|'number'|'string', minimum?: int, maximum?: int, pattern?: string}
     */
    private static function numberHeldTo(string $requirement, ?string $routed): array
    {
        if (1 === preg_match(self::WHOLE_NUMBERS, $requirement, $whole, \PREG_UNMATCHED_AS_NULL)) {
            $from = null === $whole['from0'] ? 1 : 0;
            if (null === $whole['sign']) {
                return ['type' => 'integer', 'minimum' => $from, 'maximum' => self::LARGEST_EXACT_INTEGER];
            }
            // Signed, from 1 up leaves out 0, which its pattern says.
            if (0 === $from) {
                return ['type' => 'integer', 'minimum' => -self::LARGEST_EXACT_INTEGER, 'maximum' => self::LARGEST_EXACT_INTEGER];
            }
        }

        return null === $routed ? ['type' => 'number'] : ['type' => 'string', 'pattern' => $routed];
    }

    /**
     * The fields of an input as the arguments a client sends to it: each but one whose name an
     * argument another place takes has already ({@see self::arguments()}), which is never sent
     * here. Where the server refuses that one left out, no call could succeed: that fails, naming
     * both. One only its contract requires — a PUT's `id: string`, with nothing refusing it missing —
     * is left to the argument the other place takes.
     *
     * @param 'query'|'body'                         $input
     * @param array<array-key, array<string, mixed>> $fields
     * @param list<string>                           $fieldsRequired
     * @param list<string>                           $fieldsRefused  those the server refuses left out
     * @param array<array-key, array<string, mixed>> $properties
     * @param list<string>                           $required
     * @param array<array-key, string>               $taken          by name, the place its argument goes to
     *
     * @return list<string> the names placed here
     */
    private static function place(CollectedEndpointContract $contract, string $input, array $fields, array $fieldsRequired, array $fieldsRefused, array &$properties, array &$required, array $taken): array
    {
        $placed = [];
        foreach ($fields as $name => $schema) {
            $name = (string) $name;
            if (!isset($taken[$name])) {
                $properties[$name] = $schema;
                $placed[] = $name;
                if (\in_array($name, $fieldsRequired, true)) {
                    $required[] = $name;
                }
            } elseif (\in_array($name, $fieldsRefused, true)) {
                throw new RuntimeException(\sprintf(
                    'The MCP tool %s takes the %s field "%s", which it can never send: the argument of that name fills %s. Rename one of them, or take the field out of the %s.',
                    $contract->mcp->name ?? $contract->name,
                    $input,
                    $name,
                    str_starts_with($taken[$name], '{') ? 'the path param ' . $taken[$name] : $taken[$name],
                    $input,
                ));
            }
        }

        return $placed;
    }

    /**
     * Properties by name, as JSON reads them: keys PHP holds as 0, 1, … — named by numbers — would be
     * written as a list, which `properties` can't be.
     *
     * @param array<array-key, array<string, mixed>> $properties
     *
     * @return array<array-key, array<string, mixed>>|stdClass
     */
    private static function properties(array $properties): array|stdClass
    {
        return array_is_list($properties) && [] !== $properties ? (object) $properties : $properties;
    }

    /**
     * The keys of the shape a type declares, by name — itself, or the one shape of a nullable or a
     * union; an intersection's own, where what it extends can't be read, as the top level reads them
     * ({@see ShapeType::declaredBy()}).
     *
     * @return array<string, ShapeField>
     */
    private static function shapeKeys(?ParsedType $type): array
    {
        $keys = [];
        foreach (self::declaredShape($type)->fields ?? [] as $key) {
            $keys[$key->name] = $key;
        }

        return $keys;
    }

    /**
     * The shape a type declares: itself, or the one shape of a nullable or a union; an intersection's
     * own keys, where what it extends can't be read ({@see ShapeType::declaredBy()}).
     */
    private static function declaredShape(?ParsedType $type): ?ShapeType
    {
        return ShapeType::declaredBy(self::soleMember($type, ShapeType::class) ?? self::soleMember($type, IntersectionType::class));
    }

    /**
     * The type of a list's items — of the list itself, or the one list of a nullable or a union.
     */
    private static function listItem(?ParsedType $type): ?ParsedType
    {
        return self::soleMember($type, ListType::class)?->inner;
    }

    /**
     * What a `?T` wraps, through any `?` around it — a nullable of a nullable, an alias of `T|null`
     * written `?Alias`.
     */
    private static function unwrapped(?ParsedType $type): ?ParsedType
    {
        while ($type instanceof NullableType) {
            $type = $type->inner;
        }

        return $type;
    }

    /**
     * The type itself if it is a `$kind`, or the one `$kind` among a nullable's or a union's
     * members — none when there are two to choose between.
     *
     * @template T of ParsedType
     *
     * @param class-string<T> $kind
     *
     * @return T|null
     */
    private static function soleMember(?ParsedType $type, string $kind): ?ParsedType
    {
        $type = self::unwrapped($type);
        if ($type instanceof UnionType) {
            $members = array_values(array_filter($type->types, static fn (ParsedType $member): bool => $member instanceof $kind));
            $type = 1 === \count($members) ? $members[0] : null;
        }

        return $type instanceof $kind ? $type : null;
    }

    /**
     * What the field's constraints bound a value by, as the JSON Schema keywords for its type: a
     * number's range, a string's length, a list's size. Where two bound the same side, the tighter
     * one is what a request is held to.
     *
     * A bound the schema cannot state truthfully is left out rather than approximated: one that
     * compares with another property, a length counted in anything but characters or taken after
     * a normaliser, a limit that is not a number (a date).
     *
     * @param list<Constraint> $constraints
     *
     * @return array<string, int|float>
     */
    private function bounds(array $constraints, string $type): array
    {
        $bounds = [];
        foreach ($constraints as $constraint) {
            foreach ($this->boundsOf($constraint, $type) as $keyword => $limit) {
                if (!\is_int($limit) && !\is_float($limit)) {
                    continue;
                }

                $bounds[$keyword] = isset($bounds[$keyword]) ? $this->tighter($keyword, $bounds[$keyword], $limit) : $limit;
            }
        }

        return $bounds;
    }

    /**
     * A string's Regex constraint as the schema's `pattern`, when it has exactly one and it reads the
     * same in JSON Schema's dialect ({@see self::regexPattern()}). Two must both hold, which one
     * `pattern` cannot say; one that can't be carried over would leave the other claiming to be the
     * whole rule. Counted wherever they are nested on the value ({@see HeldConstraints}): one in a
     * Sequentially or a Compound holds as one beside them, and one among an AtLeastOneOf's
     * alternatives or a When's may not hold at all, so is no pattern — and one more to count.
     *
     * A blank the server refuses the rule may match all the same (`^[A-Z]*$` under a NotBlank): a
     * minimum length of 1 refuses it too. A lookahead (`(?!$)`) would, but RE2 and JSON Schema's
     * interoperable subset don't read one.
     *
     * @param list<Constraint> $always the field's constraints that always hold ({@see HeldConstraints::always()})
     *
     * @return array{pattern?: string, minLength?: int}
     */
    private function patternOf(CollectedFormField $field, string $type, array $always): array
    {
        if ('string' !== $type) {
            return [];
        }

        $regexes = array_values(array_filter(HeldConstraints::any($field->constraints), static fn (Constraint $constraint): bool => $constraint instanceof Regex));
        $regex = $regexes[0] ?? null;
        if (1 !== \count($regexes) || null === $regex?->pattern || !\in_array($regex, $always, true)) {
            return [];
        }
        $pattern = $this->regexPattern($regex, $field);
        if (null === $pattern) {
            return [];
        }

        return $this->refusesBlank($field) && 1 === preg_match($regex->pattern, '') ? ['pattern' => $pattern, 'minLength' => 1] : ['pattern' => $pattern];
    }

    /**
     * A Regex constraint as a `pattern`, describing every value the server takes. Only a whole-value
     * rule both dialects read alike carries over ({@see PortableRegex::wholeValueRule()}), with the
     * value matched as it was sent (no normaliser, and no transformer of the form's: the rule reads
     * what that makes of the value) and a match that must succeed.
     *
     * Around the rule goes what reaches it. The form trims the value first (its `trim` option, on by
     * default), so the pattern is the rule on a trimmed value — refusing padding the server would
     * take off — unless the rule could match the padding itself. A blank value is let through where
     * nothing refuses it (refusesBlank()). And PCRE's `$` without `D` also matches before a final
     * newline, which trimming leaves none of.
     */
    private function regexPattern(Regex $regex, CollectedFormField $field): ?string
    {
        if (!$regex->match || null !== $regex->normalizer || $field->transformsValue) {
            return null;
        }

        $rule = null === $regex->pattern ? null : PortableRegex::wholeValueRule($regex->pattern);
        if (null === $rule) {
            return null;
        }
        [$inner, $flags] = $rule;

        // The rule as it reads the trimmed value. A padded value the server would trim is refused —
        // costing a caller nothing — rather than allowed with `\p{…}` padding, which only
        // Unicode-mode regex reads. Where the rule could match the padding itself (a space, a control
        // character, a negated class), a padded value it accepts may trim to one it doesn't, so there
        // is no pattern.
        if ($field->trim && PortableRegex::matchesPadding($inner)) {
            return null;
        }

        // A trimmed value has no final newline for `$` to match before.
        $newline = $field->trim || str_contains($flags, 'D') ? '' : '\n?';
        $value = '(?:' . $inner . ')' . $newline;
        // A blank value reaches the validator as null, trimmed or not, and the Regex lets it through.
        if (!$this->refusesBlank($field)) {
            $value = '' === $newline ? $value . '?' : '(?:' . $value . ')?';
        }

        return '^' . $value . '$';
    }

    private function tighter(string $keyword, int|float $current, int|float $limit): int|float
    {
        return \in_array($keyword, self::LOWER_BOUNDS, true) ? max($current, $limit) : min($current, $limit);
    }

    /**
     * @return array<string, mixed> keyword => limit, not yet known to be a number
     */
    private function boundsOf(Constraint $constraint, string $type): array
    {
        $numeric = 'integer' === $type || 'number' === $type;

        return match (true) {
            $numeric && $constraint instanceof Range => [
                'minimum' => null === $constraint->minPropertyPath ? $constraint->min : null,
                'maximum' => null === $constraint->maxPropertyPath ? $constraint->max : null,
            ],
            // Positive, PositiveOrZero, Negative and NegativeOrZero are these four against zero.
            $numeric && $constraint instanceof GreaterThanOrEqual && null === $constraint->propertyPath => ['minimum' => $constraint->value],
            $numeric && $constraint instanceof GreaterThan && null === $constraint->propertyPath => ['exclusiveMinimum' => $constraint->value],
            $numeric && $constraint instanceof LessThanOrEqual && null === $constraint->propertyPath => ['maximum' => $constraint->value],
            $numeric && $constraint instanceof LessThan && null === $constraint->propertyPath => ['exclusiveMaximum' => $constraint->value],
            'string' === $type && $constraint instanceof Length && null === $constraint->normalizer && Length::COUNT_CODEPOINTS === $constraint->countUnit => [
                'minLength' => $constraint->min,
                'maxLength' => $constraint->max,
            ],
            'array' === $type && $constraint instanceof Count => ['minItems' => $constraint->min, 'maxItems' => $constraint->max],
            'array' === $type && $constraint instanceof Choice && $constraint->multiple => ['minItems' => $constraint->min, 'maxItems' => $constraint->max],
            default => [],
        };
    }

    /**
     * The text the project's parameter-documentation attribute holds on the property the field
     * binds, when one is configured and the field binds a property.
     */
    private function description(CollectedFormField $field): ?string
    {
        if (null === $this->paramDescriptions || null === $field->ownerClass || !class_exists($field->ownerClass)) {
            return null;
        }

        return $this->paramDescriptions->on(new ReflectionProperty($field->ownerClass, $field->propertyPath ?? $field->name));
    }

    private function scalarType(CollectedFormField $field): string
    {
        return $this->scalarTypeOf($field->formTypeClass);
    }

    private function scalarTypeOf(string $formTypeClass): string
    {
        $shortName = ClassNames::short($formTypeClass);

        return match (true) {
            str_contains($shortName, 'Boolean') => 'boolean',
            str_contains($shortName, 'Integer') => 'integer',
            str_contains($shortName, 'Number'), str_contains($shortName, 'Money') => 'number',
            default => 'string',
        };
    }
}
