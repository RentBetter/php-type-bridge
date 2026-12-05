<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\Mcp;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PTGS\TypeBridge\Collector\EndpointContractCollector;
use PTGS\TypeBridge\Collector\ResponseClassCollector;
use PTGS\TypeBridge\Config\IncludeConvention;
use PTGS\TypeBridge\Mcp\McpManifestBuilder;
use PTGS\TypeBridge\Model\CollectedApiResponseClass;
use PTGS\TypeBridge\Model\CollectedEndpointContract;
use PTGS\TypeBridge\Model\CollectedEndpointRequest;
use PTGS\TypeBridge\Model\CollectedFormField;
use PTGS\TypeBridge\Model\CollectedInputReference;
use PTGS\TypeBridge\Attribute\McpEffect;
use PTGS\TypeBridge\Model\CollectedMcpHeader;
use PTGS\TypeBridge\Model\CollectedMcpTool;
use PTGS\TypeBridge\Model\CollectedPathParam;
use PTGS\TypeBridge\Model\FailedBlank;
use PTGS\TypeBridge\Parser\IntersectionType;
use PTGS\TypeBridge\Parser\ListType;
use PTGS\TypeBridge\Parser\LiteralType;
use PTGS\TypeBridge\Parser\MapType;
use PTGS\TypeBridge\Parser\NameRefType;
use PTGS\TypeBridge\Parser\NullableType;
use PTGS\TypeBridge\Parser\PhpDocShapeParser;
use PTGS\TypeBridge\Parser\ScalarType;
use PTGS\TypeBridge\Parser\ShapeField;
use PTGS\TypeBridge\Parser\ShapeType;
use PTGS\TypeBridge\Parser\UnionType;
use PTGS\TypeBridge\Parser\ValueOfType;
use PTGS\TypeBridge\Support\AttributeText;
use PTGS\TypeBridge\Support\FormTypeInspector;
use PTGS\TypeBridge\Tests\Fixture\ArgumentMcpFixtures\Common\Enum\Severity;
use PTGS\TypeBridge\Tests\Fixture\ArgumentMcpFixtures\Common\Spec\Param;
use PTGS\TypeBridge\Tests\Fixture\DescribedMcpFixtures\Common\Spec\Api;
use PTGS\TypeBridge\Tests\Fixture\Fixtures\Common\Security\RequiresScope;
use PTGS\TypeBridge\Tests\Fixture\Fixtures\Projects\Enum\ProjectStatus;
use PTGS\TypeBridge\Tests\Fixture\MultiPropertyScopeFixtures\Common\Security\Authorize;
use PTGS\TypeBridge\Tests\Fixture\MultiPropertyScopeFixtures\Ping\Response\PingResponse;
use PTGS\TypeBridge\Tests\Fixture\ConstraintFixtures\NoteCode;
use PTGS\TypeBridge\Tests\Fixture\BlankValueFixtures\Notes\Form\NoteType as BlankNoteType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\AtLeastOneOf;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Count;
use Symfony\Component\Validator\Constraints\IsTrue;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Constraints\Regex;
use Symfony\Component\Validator\Constraints\Sequentially;
use Symfony\Component\Validator\Validation;

final class McpManifestBuilderTest extends TestCase
{
    public function testBuildsToolsOnlyForMcpAnnotatedContractsWithInputSchema(): void
    {
        $manifest = (new McpManifestBuilder())->build([
            'accounts' => [
                $this->setFeatureContract(),
                // A contract with no #[McpTool] must not become a tool.
                new CollectedEndpointContract(
                    name: 'listAccountFeatures',
                    domain: 'accounts',
                    controllerClass: 'App\\ListController',
                    methodName: '__invoke',
                    responses: [],
                ),
            ],
        ]);

        self::assertSame([
            'tools' => [
                [
                    'name' => 'setAccountFeature',
                    'title' => 'Switch an account feature',
                    'description' => 'Enable or disable a feature for an account.',
                    'method' => 'PUT',
                    'path' => '/admin/accounts/{accountId}/features/{feature}',
                    'annotations' => ['readOnlyHint' => false, 'destructiveHint' => true, 'openWorldHint' => false],
                    'scopes' => ['admin:features:write'],
                    'inputSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'accountId' => ['type' => 'string'],
                            'feature' => ['type' => 'string'],
                            'enabled' => ['type' => 'boolean'],
                        ],
                        'required' => ['accountId', 'feature', 'enabled'],
                    ],
                ],
            ],
        ], $manifest);
    }

    public function testAnArgumentReadFromAHeaderSharesItsNameWithNoOther(): void
    {
        // The runtime reads `account_id` for the header; a path param of that name would never be
        // sent, or the header never be, whichever the runtime read first.
        $contract = new CollectedEndpointContract(
            name: 'showAccount',
            domain: 'accounts',
            controllerClass: 'App\\ShowController',
            methodName: '__invoke',
            responses: [],
            request: new CollectedEndpointRequest(pathParams: [new CollectedPathParam('account_id', 'string')]),
            mcp: new CollectedMcpTool(
                name: 'showAccount',
                description: 'Show an account.',
                httpMethod: 'GET',
                httpPath: '/accounts/{account_id}',
                effect: McpEffect::ReadOnly,
                title: 'Show an account',
                openWorld: false,
                headers: [new CollectedMcpHeader('account_id', 'X-Account', 'The account.', required: true)],
            ),
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('The MCP tool showAccount takes "account_id" from the header X-Account, and another of its arguments has that name');

        (new McpManifestBuilder())->build(['accounts' => [$contract]]);
    }

    public function testNamesTheArgumentsThatGoInTheQueryStringWhateverTheMethod(): void
    {
        $text = 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType';
        $contract = new CollectedEndpointContract(
            name: 'runCheck',
            domain: 'checks',
            controllerClass: 'App\\RunController',
            methodName: '__invoke',
            responses: [],
            request: new CollectedEndpointRequest(
                query: new CollectedInputReference(null, 'App\\IncludeData', 'IncludeData', 'checks', [
                    $this->scalarField('include', $text, required: false),
                    $this->scalarField('expand', $text, required: false),
                ]),
                body: new CollectedInputReference(null, 'App\\RunData', 'RunData', 'checks', [
                    $this->scalarField('reason', $text, required: false),
                ]),
            ),
            mcp: new CollectedMcpTool(name: 'runCheck', description: 'Run a check.', httpMethod: 'POST', httpPath: '/checks/run', effect: McpEffect::Additive, title: 'A tool', openWorld: true),
        );

        $tool = (new McpManifestBuilder())->build(['checks' => [$contract]])['tools'][0];

        self::assertSame(['include', 'expand'], $tool['query']);
        self::assertSame(['include', 'expand', 'reason'], array_keys($tool['inputSchema']['properties']));
        self::assertArrayNotHasKey('query', (new McpManifestBuilder())->build(['accounts' => [$this->setFeatureContract()]])['tools'][0], 'Only listed when there are any');
    }

    public function testAChoiceFieldPublishesTheValuesItAccepts(): void
    {
        // A model cannot see a PHP enum. Without the values in the schema its only way to learn them
        // is a 422, and a filter it gets wrong reads as "nothing matched" rather than as a mistake.
        $manifest = (new McpManifestBuilder())->build(['projects' => [$this->filterContract(multiple: false)]]);

        self::assertSame(
            ['type' => 'string', 'enum' => ['draft', 'active']],
            $manifest['tools'][0]['inputSchema']['properties']['status'],
        );
    }

    public function testAMultipleChoiceFieldPublishesAListOfThoseValues(): void
    {
        $manifest = (new McpManifestBuilder())->build(['projects' => [$this->filterContract(multiple: true)]]);

        self::assertSame(
            ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['draft', 'active']]],
            $manifest['tools'][0]['inputSchema']['properties']['status'],
        );
    }

    public function testEveryChoiceTypePublishesTheValuesItsBuiltFormAccepts(): void
    {
        // What a request sends is the choice list's values, whatever the choices are: an id where
        // the type matches on one, a backing value under Symfony's EnumType, the choice itself in a
        // plain list. An int-backed enum's values are strings like any other, whatever `_self`
        // declares the key as, since that is what the form reads a submitted one as.
        $properties = $this->argumentTools()['ListChecks']['inputSchema']['properties'];

        self::assertSame(['type' => 'string', 'enum' => ['SECURITY', 'COST']], $properties['area']);
        self::assertSame(['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['security', 'cost']], 'maxItems' => 2], $properties['areas']);
        self::assertSame(['type' => 'string', 'enum' => ['0', '1', '2', '3', '-1']], $properties['rank']);
        self::assertSame(['type' => 'string', 'enum' => ['low', 'high']], $properties['level']);

        // A loader may query, so the choices it would load are not published: its loader throws.
        self::assertSame(['type' => 'string'], $properties['owner']);
    }

    public function testAnAssertChoiceNarrowsTheValuesToTheOnesItAllows(): void
    {
        // On the form or on the data class, its choices are enum cases; what is published is the id
        // each one is sent as. `match: false` names the ones refused, and a Choice in a group of its
        // own narrows nothing a request can count on.
        $properties = $this->argumentTools()['RecordVerdict']['inputSchema']['properties'];

        self::assertSame(['type' => 'string', 'enum' => ['OK', 'WARNING', 'ERROR']], $properties['status']);
        self::assertSame(['type' => 'string', 'enum' => ['OK', 'WARNING', 'ERROR', 'CRITICAL']], $properties['floor']);
    }

    public function testAnArgumentIsBoundedAsItsValidationBoundsIt(): void
    {
        // A model that knows the limits sends a value inside them, rather than learning each from a
        // 422. Both places a constraint is written count, the form's option and the data class's
        // property; of two on one side, the tighter holds. A bound the schema can only misstate is
        // left out: one read off another property, or a length counted in bytes. A blank the server
        // takes, which a Length skips, is taken too.
        $properties = $this->argumentTools()['RecordVerdict']['inputSchema']['properties'];

        self::assertSame(['type' => 'integer', 'minimum' => 1, 'maximum' => 5, 'exclusiveMaximum' => 4], $properties['retries']);
        self::assertSame(['type' => 'number', 'minimum' => 0.5], $properties['ratio']);
        self::assertSame(['type' => 'string', 'anyOf' => [['maxLength' => 0], ['minLength' => 3]], 'maxLength' => 255], $properties['note']);

        $readings = $properties['readings'];
        self::assertSame(1, $readings['minItems']);
        self::assertSame(20, $readings['maxItems']);
        self::assertSame(['type' => 'string', 'maxLength' => 80], $readings['items']['properties']['label']);
    }

    public function testAnArgumentIsDescribedByTheParameterAttributeOnItsProperty(): void
    {
        // Read as a tool's own description is, a list joined with a space; an entry's fields are
        // described off the entry's data class. A property without the attribute has no description.
        $properties = $this->argumentTools(new AttributeText(Param::class, null, 'mcpParamDescriptionProperty'))['RecordVerdict']['inputSchema']['properties'];

        self::assertSame(['type' => 'string', 'enum' => ['OK', 'WARNING', 'ERROR'], 'description' => 'The verdict.'], $properties['status']);
        self::assertSame('The lowest status that alerts. Never SKIPPED.', $properties['floor']['description']);
        self::assertSame('The evidence, one entry per figure.', $properties['readings']['description']);
        self::assertSame(['type' => 'string', 'maxLength' => 80, 'description' => 'What was measured.'], $properties['readings']['items']['properties']['label']);
        self::assertSame('The figure as read. With its unit, where it has one.', $properties['readings']['items']['properties']['value']['description']);
        self::assertArrayNotHasKey('description', $properties['note']);
    }

    public function testFailsWhenTheNamedParameterDescriptionPropertyDoesNotExist(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('on "PTGS\\TypeBridge\\Tests\\Fixture\\ArgumentMcpFixtures\\Checks\\Input\\RecordVerdictData::$status" has no property "summary" (named by the mcpParamDescriptionProperty config)');

        $this->argumentTools(new AttributeText(Param::class, 'summary', 'mcpParamDescriptionProperty'));
    }

    public function testSortsToolsByName(): void
    {
        $manifest = (new McpManifestBuilder())->build([
            'd' => [$this->toolContract('zebra')],
            'a' => [$this->toolContract('alpha')],
        ]);

        $names = array_map(static fn (array $tool): mixed => $tool['name'], $manifest['tools']);
        self::assertSame(['alpha', 'zebra'], $names);
        // No scope attribute configured -> no scopes key rather than an empty list.
        self::assertArrayNotHasKey('scopes', $manifest['tools'][0]);
    }

    public function testInheritsTheDescriptionFromTheConfiguredDocumentationAttribute(): void
    {
        // Resolution order, one endpoint each: the tool's own text wins over the attribute's,
        // the attribute's (a list, joined) over the docblock's, and the docblock stands in when
        // neither exists.
        $byName = $this->describedTools(new EndpointContractCollector(mcpDescriptionAttribute: Api::class));

        self::assertSame('Show one ping, per the tool.', $byName['ShowPing']['description']);
        self::assertSame('List the pings. Newest first.', $byName['ListPings']['description']);
        self::assertSame('Count the pings.', $byName['CountPings']['description']);
    }

    public function testWithoutAConfiguredAttributeTheDocblockSummaryStandsIn(): void
    {
        // The documentation attribute is invisible until configured, so ListPings falls through
        // to its docblock; a summary is the text before the first blank line or tag.
        $byName = $this->describedTools(new EndpointContractCollector());

        self::assertSame('Show one ping, per the tool.', $byName['ShowPing']['description']);
        self::assertSame('List the pings, per the docblock.', $byName['ListPings']['description']);
        self::assertSame('Count the pings.', $byName['CountPings']['description']);
    }

    public function testFailsWhenTheNamedDescriptionPropertyDoesNotExist(): void
    {
        $srcDir = __DIR__ . '/../Fixture/DescribedMcpFixtures';
        $responseIndex = (new ResponseClassCollector())->collectIndex($srcDir);
        $collector = new EndpointContractCollector(
            mcpDescriptionAttribute: Api::class,
            mcpDescriptionProperty: 'summary',
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('has no property "summary"');

        $collector->collect($srcDir, $responseIndex);
    }

    public function testEveryToolCarriesATitleAndEveryHintExplicitly(): void
    {
        $byName = $this->hintedTools();

        // Each effect maps to MCP's two hints: ReadOnly, Destructive, and Additive (neither).
        self::assertSame(['readOnlyHint' => true, 'destructiveHint' => false, 'openWorldHint' => true], $byName['ListThings']['annotations']);
        self::assertSame(['readOnlyHint' => false, 'destructiveHint' => true, 'openWorldHint' => true], $byName['RemoveThing']['annotations']);

        // A write that only adds still writes: not read-only, and not destructive either.
        self::assertSame(['readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => true], $byName['RunThing']['annotations']);

        // A POST that only reads says ReadOnly.
        self::assertSame(['readOnlyHint' => true, 'destructiveHint' => false, 'openWorldHint' => true], $byName['SearchThings']['annotations']);

        // Open or closed is what the endpoint states.
        self::assertSame(['readOnlyHint' => false, 'destructiveHint' => true, 'openWorldHint' => false], $byName['RenameThing']['annotations']);

        // A route that declares no method is called with GET, but answers every method, so it may
        // claim a write: GET-only-reads is enforced for a route that declares GET.
        self::assertSame('GET', $byName['ArchiveThing']['method']);
        self::assertSame(['readOnlyHint' => false, 'destructiveHint' => true, 'openWorldHint' => true], $byName['ArchiveThing']['annotations']);
    }

    public function testATitleIsTheToolNameInWordsUnlessTheToolGivesOne(): void
    {
        $byName = $this->hintedTools();

        self::assertSame('List things', $byName['ListThings']['title']);
        self::assertSame('Search things', $byName['SearchThings']['title']);
        self::assertSame('Email thing owner', $byName['email_thing_owner']['title']);
        self::assertSame('List api keys for owner', $byName['ListAPIKeys.for-owner']['title']);
        self::assertSame('Rename a thing', $byName['RenameThing']['title']);
    }

    public function testAnOpenToolsReasonIsPublishedForReportingAndNowhereElse(): void
    {
        $byName = $this->hintedTools();

        self::assertSame('Emails the thing\'s owner.', $byName['email_thing_owner']['openWorldReason']);
        self::assertTrue($byName['email_thing_owner']['annotations']['openWorldHint']);
        // No reason given, no key: an absent reason is not an empty one.
        self::assertArrayNotHasKey('openWorldReason', $byName['ListThings']);
        // It is no MCP annotation, so a runtime passing annotations through never sends it to a client.
        self::assertArrayNotHasKey('openWorldReason', $byName['email_thing_owner']['annotations']);
    }

    public function testFailsWhenAClosedToolGivesAReasonItReachesOutside(): void
    {
        $srcDir = __DIR__ . '/../Fixture/ClosedWithReasonMcpFixtures';
        $responseIndex = (new ResponseClassCollector())->collectIndex($srcDir);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('gives #[McpTool] an `openWorldReason` but says `openWorld: false`');

        (new EndpointContractCollector())->collect($srcDir, $responseIndex);
    }

    public function testFailsWhenAnOpenToolsReasonIsLeftBlank(): void
    {
        $srcDir = __DIR__ . '/../Fixture/BlankReasonMcpFixtures';
        $responseIndex = (new ResponseClassCollector())->collectIndex($srcDir);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('gives #[McpTool] a blank `openWorldReason`');

        (new EndpointContractCollector())->collect($srcDir, $responseIndex);
    }

    public function testAClosedToolPublishesNoReasonEvenWhenOneIsCollected(): void
    {
        // The collector refuses the pair; a contract built some other way must not publish it either.
        $contract = $this->toolContract('notifyThings');
        $mcp = $contract->mcp;
        self::assertNotNull($mcp);
        $closed = new CollectedEndpointContract(
            name: $contract->name,
            domain: $contract->domain,
            controllerClass: $contract->controllerClass,
            methodName: $contract->methodName,
            responses: $contract->responses,
            mcp: new CollectedMcpTool(
                name: $mcp->name,
                description: $mcp->description,
                httpMethod: $mcp->httpMethod,
                httpPath: $mcp->httpPath,
                effect: $mcp->effect,
                title: $mcp->title,
                openWorld: false,
                openWorldReason: 'Texts the owner.',
            ),
        );

        $tool = (new McpManifestBuilder())->build(['things' => [$closed]])['tools'][0];

        self::assertFalse($tool['annotations']['openWorldHint']);
        self::assertArrayNotHasKey('openWorldReason', $tool);
    }

    public function testAToolWrittenWithoutItsEffectFailsNamingItsEndpoint(): void
    {
        $srcDir = __DIR__ . '/../Fixture/UnstatedEffectMcpFixtures';
        $responseIndex = (new ResponseClassCollector())->collectIndex($srcDir);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/Endpoint ".*PingController::pingAction" has an #\\[McpTool\\] PHP can\'t build .*Every tool states `effect:/');

        (new EndpointContractCollector())->collect($srcDir, $responseIndex);
    }

    public function testFailsWhenAGetToolSaysItDoesAnythingButRead(): void
    {
        $srcDir = __DIR__ . '/../Fixture/ContradictoryMcpFixtures';
        $responseIndex = (new ResponseClassCollector())->collectIndex($srcDir);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/says `effect: McpEffect::Destructive` on its #\\[McpTool\\], but a route answering only GET only reads/');

        (new EndpointContractCollector())->collect($srcDir, $responseIndex);
    }

    public function testFailsWhenAnMcpToolHasNoDescriptionFromAnySource(): void
    {
        // An absent key is not an option: a tool the model cannot read is worse than a build
        // break, and a project compiling its manifest into the container sees it there.
        $srcDir = __DIR__ . '/../Fixture/UndescribedMcpFixtures';
        $responseIndex = (new ResponseClassCollector())->collectIndex($srcDir);
        $collector = new EndpointContractCollector();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('has no description');

        $collector->collect($srcDir, $responseIndex);
    }

    public function testCollectsMcpToolsFromAnnotatedFixtureControllers(): void
    {
        $srcDir = __DIR__ . '/../Fixture/Fixtures';
        $responseIndex = (new ResponseClassCollector())->collectIndex($srcDir);
        $contracts = (new EndpointContractCollector())->collect($srcDir, $responseIndex);

        $manifest = (new McpManifestBuilder())->build($contracts);

        $byName = [];
        foreach ($manifest['tools'] as $tool) {
            $name = $tool['name'];
            self::assertIsString($name);
            $byName[$name] = $tool;
        }

        // Opt-in: only the two #[McpTool]-annotated endpoints become tools.
        self::assertSame(['CreateProject', 'DeleteProject'], array_keys($byName));

        self::assertSame('POST', $byName['CreateProject']['method']);
        self::assertSame('/api/projects', $byName['CreateProject']['path']);
        self::assertArrayHasKey('inputSchema', $byName['CreateProject']);

        // Delete's {id} path param is route-derived: Requirement::POSITIVE_INT -> number, an integer
        // of at least 1 as the requirement matches.
        self::assertSame('DELETE', $byName['DeleteProject']['method']);
        self::assertSame('/api/projects/{id}', $byName['DeleteProject']['path']);
        self::assertSame(['readOnlyHint' => false, 'destructiveHint' => true, 'openWorldHint' => true], $byName['DeleteProject']['annotations']);
        self::assertSame([
            'type' => 'object',
            'properties' => ['id' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 9007199254740991]],
            'required' => ['id'],
        ], $byName['DeleteProject']['inputSchema']);

        // Without a configured scope attribute the fixture scopes are not collected.
        self::assertArrayNotHasKey('scopes', $byName['CreateProject']);
    }

    public function testCollectsScopesFromConfiguredScopeAttribute(): void
    {
        $srcDir = __DIR__ . '/../Fixture/Fixtures';
        $responseIndex = (new ResponseClassCollector())->collectIndex($srcDir);
        $contracts = (new EndpointContractCollector(mcpScopeAttribute: RequiresScope::class))
            ->collect($srcDir, $responseIndex);

        $manifest = (new McpManifestBuilder())->build($contracts);

        $byName = [];
        foreach ($manifest['tools'] as $tool) {
            $name = $tool['name'];
            self::assertIsString($name);
            $byName[$name] = $tool;
        }

        // Class-level scopes come first, then method-level; enum values read as their
        // backed strings, raw strings pass through, duplicates collapse.
        self::assertSame(
            ['projects:read', 'projects:write', 'projects:publish'],
            $byName['CreateProject']['scopes'],
        );

        // Delete has no method-level attribute — the class-level scope alone applies.
        self::assertSame(['projects:read'], $byName['DeleteProject']['scopes']);
    }

    public function testFailsWhenAnMcpToolEndpointLacksTheScopeAttribute(): void
    {
        $srcDir = __DIR__ . '/../Fixture/MissingScopeFixtures';
        $responseIndex = (new ResponseClassCollector())->collectIndex($srcDir);
        $collector = new EndpointContractCollector(mcpScopeAttribute: RequiresScope::class);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('is exposed as an MCP tool but does not declare');

        $collector->collect($srcDir, $responseIndex);
    }

    public function testReadsEveryPublicPropertyWhenNoScopePropertyIsNamed(): void
    {
        // The permissive default, and why mcpScopeProperty exists: a scope attribute that also
        // carries an entity map contributes those class names as scopes, producing a tool gated
        // on a scope no token can ever hold.
        $srcDir = __DIR__ . '/../Fixture/MultiPropertyScopeFixtures';
        $responseIndex = (new ResponseClassCollector())->collectIndex($srcDir);
        $contracts = (new EndpointContractCollector(mcpScopeAttribute: Authorize::class))
            ->collect($srcDir, $responseIndex);

        $manifest = (new McpManifestBuilder())->build($contracts);

        self::assertSame([
            'projects:read',
            PingResponse::class,
        ], $manifest['tools'][0]['scopes']);
    }

    public function testNamingTheScopePropertyReadsOnlyThatProperty(): void
    {
        $srcDir = __DIR__ . '/../Fixture/MultiPropertyScopeFixtures';
        $responseIndex = (new ResponseClassCollector())->collectIndex($srcDir);
        $contracts = (new EndpointContractCollector(
            mcpScopeAttribute: Authorize::class,
            mcpScopeProperty: 'scope',
        ))->collect($srcDir, $responseIndex);

        $manifest = (new McpManifestBuilder())->build($contracts);

        self::assertSame(['projects:read'], $manifest['tools'][0]['scopes']);
    }

    public function testFailsWhenTheNamedScopePropertyDoesNotExist(): void
    {
        $srcDir = __DIR__ . '/../Fixture/MultiPropertyScopeFixtures';
        $responseIndex = (new ResponseClassCollector())->collectIndex($srcDir);
        $collector = new EndpointContractCollector(
            mcpScopeAttribute: Authorize::class,
            mcpScopeProperty: 'permissions',
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('has no property "permissions"');

        $collector->collect($srcDir, $responseIndex);
    }

    public function testSkipsClassesThatCannotLoadInThisInstall(): void
    {
        // A project keeps tooling-only classes under src/ — PHPStan rules whose interfaces
        // come from a require-dev package. In a --no-dev image their declaration throws,
        // and a whole-tree scan that let that escape would take the container build down.
        $srcDir = __DIR__ . '/../Fixture/UnloadableFixtures';
        $responseIndex = (new ResponseClassCollector())->collectIndex($srcDir);
        $contracts = (new EndpointContractCollector(mcpScopeAttribute: RequiresScope::class))
            ->collect($srcDir, $responseIndex);

        $manifest = (new McpManifestBuilder())->build($contracts);

        self::assertSame(['Ping'], array_column($manifest['tools'], 'name'));
        self::assertSame(['ping:read'], $manifest['tools'][0]['scopes']);
    }

    public function testAnEndpointWithNoInputEmitsABareObjectSchema(): void
    {
        // `properties` is omitted rather than emitted empty: a PHP [] encodes as a JSON
        // array, and JSON Schema requires `properties` to be an object.
        $manifest = (new McpManifestBuilder())->build(['misc' => [$this->toolContract('ping')]]);

        self::assertSame(['type' => 'object'], $manifest['tools'][0]['inputSchema']);
    }

    public function testACollectionFieldIsAnArrayOfItsEntryShape(): void
    {
        // A collection has no children of its own at build time, only a prototype: the
        // entry's fields arrive as entryChildren, and a scalar entry has none.
        $contract = new CollectedEndpointContract(
            name: 'recordVerdict',
            domain: 'checks',
            controllerClass: 'App\\RecordController',
            methodName: '__invoke',
            responses: [],
            request: new CollectedEndpointRequest(
                body: new CollectedInputReference(
                    formClass: null,
                    ownerClass: 'App\\RecordVerdictData',
                    typeName: 'RecordVerdictData',
                    domain: 'checks',
                    fields: [
                        $this->collectionField('readings', 'App\\Form\\ReadingType', required: false, entryChildren: [
                            $this->scalarField('label', 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType', required: true),
                            $this->scalarField('baseline', 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType', required: false),
                        ]),
                        $this->collectionField('tags', 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType', required: true),
                    ],
                ),
            ),
            mcp: new CollectedMcpTool(
                name: 'recordVerdict',
                description: 'Record a verdict.',
                httpMethod: 'POST',
                httpPath: '/checks/verdicts',
                effect: McpEffect::Destructive,
                title: 'A tool',
                openWorld: true,
            ),
        );

        $manifest = (new McpManifestBuilder())->build(['checks' => [$contract]]);

        self::assertSame([
            'type' => 'object',
            'properties' => [
                'readings' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'label' => ['type' => 'string'],
                            'baseline' => ['type' => 'string'],
                        ],
                        'required' => ['label'],
                    ],
                ],
                'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
            ],
            'required' => ['tags'],
        ], $manifest['tools'][0]['inputSchema']);
    }

    /**
     * The DescribedMcpFixtures tools as the given collector resolves them, keyed by name.
     *
     * @return array<string, array<string, mixed>>
     */
    private function describedTools(EndpointContractCollector $collector): array
    {
        $srcDir = __DIR__ . '/../Fixture/DescribedMcpFixtures';
        $contracts = $collector->collect($srcDir, (new ResponseClassCollector())->collectIndex($srcDir));

        $byName = [];
        foreach ((new McpManifestBuilder())->build($contracts)['tools'] as $tool) {
            $name = $tool['name'];
            self::assertIsString($name);
            $byName[$name] = $tool;
        }

        return $byName;
    }

    /**
     * The HintedMcpFixtures tools, keyed by name.
     *
     * @return array<string, array<string, mixed>>
     */
    private function hintedTools(): array
    {
        $srcDir = __DIR__ . '/../Fixture/HintedMcpFixtures';
        $contracts = (new EndpointContractCollector())->collect($srcDir, (new ResponseClassCollector())->collectIndex($srcDir));

        return array_column((new McpManifestBuilder())->build($contracts)['tools'], null, 'name');
    }

    /**
     * The ArgumentMcpFixtures tools, collected from their forms, keyed by name.
     *
     * @return array<string, array<string, mixed>>
     */
    private function argumentTools(?AttributeText $paramDescriptions = null): array
    {
        $srcDir = __DIR__ . '/../Fixture/ArgumentMcpFixtures';
        $contracts = (new EndpointContractCollector())->collect($srcDir, (new ResponseClassCollector())->collectIndex($srcDir));

        return array_column((new McpManifestBuilder(paramDescriptions: $paramDescriptions))->build($contracts)['tools'], null, 'name');
    }

    /**
     * @param list<CollectedFormField> $entryChildren
     */
    private function collectionField(string $name, string $entryTypeClass, bool $required, array $entryChildren = []): CollectedFormField
    {
        return new CollectedFormField(
            name: $name,
            formTypeClass: 'Symfony\\Component\\Form\\Extension\\Core\\Type\\CollectionType',
            required: $required,
            mapped: true,
            compound: true,
            dataClass: null,
            entryTypeClass: $entryTypeClass,
            entryChildren: $entryChildren,
        );
    }

    private function scalarField(string $name, string $formTypeClass, bool $required): CollectedFormField
    {
        return new CollectedFormField(
            name: $name,
            formTypeClass: $formTypeClass,
            required: $required,
            mapped: true,
            compound: false,
            dataClass: null,
        );
    }

    /**
     * A list endpoint filtered by a status enum — one of them, or several.
     */
    private function filterContract(bool $multiple): CollectedEndpointContract
    {
        return new CollectedEndpointContract(
            name: 'listProjects',
            domain: 'projects',
            controllerClass: 'App\\ListController',
            methodName: '__invoke',
            responses: [],
            request: new CollectedEndpointRequest(
                query: new CollectedInputReference(
                    formClass: null,
                    ownerClass: 'App\\ProjectFilterData',
                    typeName: 'ProjectFilterData',
                    domain: 'projects',
                    fields: [
                        new CollectedFormField(
                            name: 'status',
                            formTypeClass: 'Symfony\\Component\\Form\\Extension\\Core\\Type\\EnumType',
                            required: false,
                            mapped: true,
                            compound: false,
                            dataClass: null,
                            enumClass: ProjectStatus::class,
                            multiple: $multiple,
                            choiceValues: ['draft', 'active'],
                        ),
                    ],
                ),
            ),
            mcp: new CollectedMcpTool(
                name: 'listProjects',
                description: 'The projects.',
                httpMethod: 'GET',
                httpPath: '/projects',
                effect: McpEffect::ReadOnly,
                title: 'A tool',
                openWorld: true,
            ),
        );
    }

    private function setFeatureContract(): CollectedEndpointContract
    {
        return new CollectedEndpointContract(
            name: 'setAccountFeature',
            domain: 'accounts',
            controllerClass: 'App\\SetController',
            methodName: '__invoke',
            responses: [],
            request: new CollectedEndpointRequest(
                body: new CollectedInputReference(
                    formClass: null,
                    ownerClass: 'App\\SetAccountFeatureData',
                    typeName: 'SetAccountFeatureData',
                    domain: 'accounts',
                    fields: [
                        new CollectedFormField(
                            name: 'enabled',
                            formTypeClass: 'App\\Form\\BooleanType',
                            required: true,
                            mapped: true,
                            compound: false,
                            dataClass: null,
                        ),
                    ],
                ),
                pathParams: [
                    new CollectedPathParam('accountId', 'string'),
                    new CollectedPathParam('feature', 'string'),
                ],
            ),
            mcp: new CollectedMcpTool(
                name: 'setAccountFeature',
                description: 'Enable or disable a feature for an account.',
                httpMethod: 'PUT',
                httpPath: '/admin/accounts/{accountId}/features/{feature}',
                effect: McpEffect::Destructive,
                title: 'Switch an account feature',
                openWorld: false,
                scopes: ['admin:features:write'],
            ),
        );
    }

    private function toolContract(string $name, ?int $status = null): CollectedEndpointContract
    {
        return new CollectedEndpointContract(
            name: $name,
            domain: 'misc',
            controllerClass: 'App\\Controller',
            methodName: '__invoke',
            responses: null === $status ? [] : [$this->response($status)],
            mcp: new CollectedMcpTool(
                name: $name,
                description: ucfirst($name) . '.',
                httpMethod: 'GET',
                httpPath: '/' . $name,
                effect: McpEffect::ReadOnly,
                title: 'A tool',
                openWorld: true,
            ),
        );
    }

    /**
     * Every tool whose response has a body takes the include query parameters, described as
     * configured and sent in the query string, without its query form declaring them; one
     * answering 204 takes none, and one whose form declares them gets each once.
     */
    public function testAToolWithAResponseBodyTakesTheIncludeQuery(): void
    {
        $builder = new McpManifestBuilder(new IncludeConvention(query: ['include' => 'Opt-in parts.', 'expand' => 'Records in place.']));

        $tool = $builder->build(['misc' => [$this->toolContract('listThings', status: 200)]])['tools'][0];
        self::assertSame(['include', 'expand'], $tool['query']);
        self::assertSame(['type' => 'string', 'description' => 'Opt-in parts.'], $tool['inputSchema']['properties']['include']);
        self::assertSame(['type' => 'string', 'description' => 'Records in place.'], $tool['inputSchema']['properties']['expand']);

        $noContent = $builder->build(['misc' => [$this->toolContract('deleteThing', status: 204)]])['tools'][0];
        self::assertArrayNotHasKey('query', $noContent);
        self::assertSame(['type' => 'object'], $noContent['inputSchema']);
    }

    public function testAQueryFormThatDeclaresThemStillListsEachOnce(): void
    {
        $text = 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType';
        $contract = new CollectedEndpointContract(
            name: 'listThings',
            domain: 'misc',
            controllerClass: 'App\\Controller',
            methodName: '__invoke',
            responses: [$this->response(200)],
            request: new CollectedEndpointRequest(
                query: new CollectedInputReference(null, 'App\\ThingFilter', 'ThingFilter', 'misc', [
                    $this->scalarField('include', $text, required: false),
                    $this->scalarField('name', $text, required: false),
                ]),
            ),
            mcp: new CollectedMcpTool(name: 'listThings', description: 'List things.', httpMethod: 'GET', httpPath: '/things', effect: McpEffect::ReadOnly, title: 'A tool', openWorld: true),
        );

        $tool = (new McpManifestBuilder(new IncludeConvention(query: ['include' => 'Opt-in parts.', 'expand' => 'Records in place.'])))->build(['misc' => [$contract]])['tools'][0];

        self::assertSame(['include', 'name', 'expand'], $tool['query']);
        self::assertSame(['include', 'name', 'expand'], array_keys($tool['inputSchema']['properties']));
    }

    public function testAFilterTheContractMakesOptionalIsNotRequiredWhateverItsFormSays(): void
    {
        // A form field is `required` unless it says otherwise, and a filter form rarely does. Read
        // off the form, every filter of a list would be mandatory, and a model could list nothing
        // without inventing a value for each.
        $text = 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType';
        $tool = $this->toolTaking(
            fields: [
                $this->scalarField('assignee', $text, required: true),
                $this->scalarField('project', $text, required: true),
            ],
            contract: new ShapeType([
                new ShapeField('assignee', new ScalarType('string'), optional: true),
                new ShapeField('project', new ScalarType('string'), optional: true),
            ]),
        );

        self::assertSame(['assignee', 'project'], array_keys($tool['inputSchema']['properties']));
        self::assertArrayNotHasKey('required', $tool['inputSchema']);
    }

    public function testAKeyTheContractRequiresIsRequiredEvenWhereItsFormIsLenient(): void
    {
        $text = 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType';
        $tool = $this->toolTaking(
            fields: [
                $this->scalarField('title', $text, required: false),
                $this->scalarField('notes', $text, required: false),
            ],
            contract: new ShapeType([
                new ShapeField('title', new ScalarType('non-empty-string'), optional: false),
                new ShapeField('notes', new ScalarType('string'), optional: true),
            ]),
        );

        self::assertSame(['title'], $tool['inputSchema']['required']);
    }

    public function testARequestThatMakesSomethingRequiresWhatItsFormRefusesBlank(): void
    {
        // One contract serves a create and an update, so it declares every key optional: right for
        // the update, which changes only what it is sent, and wrong for the create, which refuses a
        // name it isn't given. The field's NotBlank is what says so.
        $text = 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType';
        $fields = [
            new CollectedFormField(name: 'name', formTypeClass: $text, required: true, mapped: true, compound: false, dataClass: null, constraints: [new NotBlank()]),
            $this->scalarField('notes', $text, required: true),
        ];
        $contract = new ShapeType([
            new ShapeField('name', new ScalarType('string'), optional: true),
            new ShapeField('notes', new ScalarType('string'), optional: true),
        ]);

        self::assertSame(['name'], $this->toolWithBody('POST', $fields, $contract, clearMissing: true)['inputSchema']['required']);
        self::assertArrayNotHasKey('required', $this->toolWithBody('PUT', $fields, $contract)['inputSchema']);
    }

    public function testAKeyThatTakesAnIdOrTheFieldsToMakeOneIsPublishedAsEither(): void
    {
        // The form binds only the object; a string is lifted out before submit. The contract says
        // both, and a model must be able to send either.
        $text = 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType';
        $artefact = new CollectedFormField(
            name: 'artefact',
            formTypeClass: 'App\\EmbeddedArtefactType',
            required: false,
            mapped: true,
            compound: true,
            dataClass: 'App\\ArtefactData',
            children: [$this->scalarField('name', $text, required: true)],
        );
        $contract = new ShapeType([
            new ShapeField('artefact', new UnionType([new ScalarType('string'), new ShapeType([new ShapeField('name', new ScalarType('string'), optional: false)])]), optional: false),
        ]);

        $tool = $this->toolWithBody('POST', [$artefact], $contract);

        self::assertSame(
            ['anyOf' => [['type' => 'string'], ['type' => 'object', 'properties' => ['name' => ['type' => 'string']], 'required' => ['name']]]],
            $tool['inputSchema']['properties']['artefact'],
        );
        self::assertSame(['artefact'], $tool['inputSchema']['required']);
    }

    public function testAFieldWhoseTypeReadsItWholeIsPublishedAsItsDataClassDeclares(): void
    {
        // LabelsType reads what is sent before Symfony maps anything, so its form has no children
        // and once published as a string, which a client checking arguments refused in every form
        // the endpoint accepts. Its data class's `_self` is the only thing that says what it takes —
        // read through the aliases it is written with, the keys it extends included, as the Endpoint
        // reads them.
        $labels = $this->argumentTools()['RecordVerdict']['inputSchema']['properties']['labels'];

        self::assertSame([
            'type' => 'object',
            'properties' => [
                'remove' => ['type' => 'array', 'items' => ['type' => 'string']],
                'set' => ['type' => 'array', 'items' => ['anyOf' => [
                    ['type' => 'string'],
                    ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'colour' => ['type' => 'string']], 'required' => ['name']],
                ]]],
                'mode' => ['enum' => ['merge', 'replace']],
                'reason' => ['type' => ['string', 'null']],
            ],
        ], $labels);
    }

    public function testAWholeValueFieldWhoseContractNamesATypeStatedElsewhereIsAnObject(): void
    {
        // An alias is resolved by the emitter, not here; publishing half a shape would refuse the
        // half it left out. That it is an object is still so: a string is no labels.
        $labels = new CollectedFormField(
            name: 'labels',
            formTypeClass: 'App\\LabelsType',
            required: false,
            mapped: true,
            compound: true,
            dataClass: 'App\\LabelOperations',
            contract: new ShapeType([
                new ShapeField('set', new ListType(new NameRefType('Label')), optional: true),
            ]),
        );

        $tool = $this->toolWithBody('PUT', [$labels], new ShapeType([]));

        self::assertSame(['type' => 'object'], $tool['inputSchema']['properties']['labels']);
    }

    public function testALiteralUnionAllowsEachOfItsValues(): void
    {
        // '1' and 1, true and 1: JSON tells each pair apart, and the contract allows both.
        $spec = new CollectedFormField(name: 'spec', formTypeClass: 'App\\SpecType', required: false, mapped: true, compound: true, dataClass: 'App\\Spec', contract: $this->shape("array{code: '1'|1, flag: true|1, level: 1|1, kind: 'a'|int}"));

        $properties = $this->toolWithBody('PUT', [$spec], new ShapeType([]))['inputSchema']['properties']['spec']['properties'];
        self::assertSame(['enum' => ['1', 1]], $properties['code']);
        self::assertArrayHasKey('anyOf', $properties['kind'], 'Not every member a literal: either of them');
        self::assertSame(['enum' => [true, 1]], $properties['flag']);
        self::assertSame(['enum' => [1]], $properties['level']);
    }

    public function testAMapAnIntMayKeyTakesAListToo(): void
    {
        // A JSON list decodes to the array 0..n keys it, which an int or any key takes — the
        // TypeScript says so, and the server takes it. A map of string keys takes only an object.
        $spec = new CollectedFormField(name: 'spec', formTypeClass: 'App\\SpecType', required: false, mapped: true, compound: true, dataClass: 'App\\Spec', contract: $this->shape('array{tags: array<array-key, string>, ids: array<int, string>, any: iterable<string>, byName: array<string, int>, either: array<int|string, string>, byFloat: array<float, string>, byNumber: array<int|float, string>}'));

        $properties = $this->toolWithBody('PUT', [$spec], new ShapeType([]))['inputSchema']['properties']['spec']['properties'];
        $strings = ['anyOf' => [['type' => 'object', 'additionalProperties' => ['type' => 'string']], ['type' => 'array', 'items' => ['type' => 'string']]]];
        self::assertSame($strings, $properties['tags']);
        self::assertSame($strings, $properties['ids']);
        self::assertSame($strings, $properties['any']);
        self::assertSame(['type' => 'object', 'additionalProperties' => ['type' => 'integer']], $properties['byName']);
        // Every key an array has is any key; PHP keys a float as the int it truncates to.
        self::assertSame($strings, $properties['either']);
        self::assertSame($strings, $properties['byFloat']);
        self::assertSame($strings, $properties['byNumber']);
    }

    public function testAMapWhoseKeyIsEveryIntTakesAList(): void
    {
        // A list decodes to the ints 0..n, every one of which a key of an int takes, beside a
        // literal or not. A key of int literals — or an int-backed enum's values, or a project-wide
        // alias of literals — takes only some of them: the TypeScript is a Record of those keys,
        // which no list is.
        $spec = new CollectedFormField(name: 'spec', formTypeClass: 'App\\SpecType', required: false, mapped: true, compound: true, dataClass: 'App\\Spec', contract: $this->shape("array{withTotal: array<int|'total', string>, firstTwo: array<0|1, string>, named: array<'a'|'b', string>, byLang: array<Lang, string>, byKey: array<Key, string>}"));

        $properties = $this->toolWithBody('PUT', [$spec], new ShapeType([]), typeAliases: ['Lang' => "'en' | 'fr'", 'Key' => 'string | number'])['inputSchema']['properties']['spec']['properties'];
        $strings = ['anyOf' => [['type' => 'object', 'additionalProperties' => ['type' => 'string']], ['type' => 'array', 'items' => ['type' => 'string']]]];
        $object = ['type' => 'object', 'additionalProperties' => ['type' => 'string']];
        self::assertSame($strings, $properties['withTotal']);
        self::assertSame($object, $properties['firstTwo']);
        self::assertSame($object, $properties['named']);
        self::assertSame($object, $properties['byLang']);
        self::assertSame($strings, $properties['byKey']);

        // An int-backed enum's values are some ints; a string-backed one's strings.
        $enums = new CollectedFormField(name: 'spec', formTypeClass: 'App\\SpecType', required: false, mapped: true, compound: true, dataClass: 'App\\Spec', contract: new ShapeType([
            new ShapeField('bySeverity', new MapType(new ValueOfType(Severity::class), new ScalarType('string')), optional: false),
            new ShapeField('byStatus', new MapType(new ValueOfType(ProjectStatus::class), new ScalarType('string')), optional: false),
        ]));
        $properties = $this->toolWithBody('PUT', [$enums], new ShapeType([]))['inputSchema']['properties']['spec']['properties'];
        self::assertSame($object, $properties['bySeverity']);
        self::assertSame($object, $properties['byStatus']);
    }

    public function testAMapKeyedByAnAliasOfTheDataClassIsReadAsItIsDeclared(): void
    {
        // `byCode: array<Code, int>`, `Code` an alias of `'a'|'b'`: the shape keeps its keys.
        $srcDir = __DIR__ . '/../Fixture/MapKeyMcpFixtures';
        $contracts = (new EndpointContractCollector())->collect($srcDir, (new ResponseClassCollector())->collectIndex($srcDir));

        $spec = (new McpManifestBuilder())->build($contracts)['tools'][0]['inputSchema']['properties']['spec'];
        self::assertSame(['name', 'byCode'], $spec['required'] ?? null);
        self::assertSame(['type' => 'object', 'additionalProperties' => ['type' => 'integer']], $spec['properties']['byCode'] ?? null);
    }

    public function testAMapKeyedByANameIsKeyedAsTheNameReads(): void
    {
        // A project-wide alias of a number is an int's key, of a string a string's; a name the
        // builder can't read here may be either, so the map takes a list too.
        $spec = new CollectedFormField(name: 'spec', formTypeClass: 'App\\SpecType', required: false, mapped: true, compound: true, dataClass: 'App\\Spec', contract: $this->shape('array{byNum: array<Num, string>, byStr: array<Str, string>}'));
        $properties = $this->toolWithBody('PUT', [$spec], new ShapeType([]), typeAliases: ['Num' => 'number', 'Str' => 'string'])['inputSchema']['properties']['spec']['properties'];
        self::assertSame(['anyOf' => [['type' => 'object', 'additionalProperties' => ['type' => 'string']], ['type' => 'array', 'items' => ['type' => 'string']]]], $properties['byNum']);
        self::assertSame(['type' => 'object', 'additionalProperties' => ['type' => 'string']], $properties['byStr']);

        $unread = new CollectedFormField(name: 'spec', formTypeClass: 'App\\SpecType', required: false, mapped: true, compound: true, dataClass: 'App\\Spec', contract: $this->shape('array{byCode: array<Code, string>, byKind: array<self::KIND_*, string>}'));
        $unreadProperties = $this->toolWithBody('PUT', [$unread], new ShapeType([]))['inputSchema']['properties']['spec']['properties'];
        $either = ['anyOf' => [['type' => 'object', 'additionalProperties' => ['type' => 'string']], ['type' => 'array', 'items' => ['type' => 'string']]]];
        self::assertSame($either, $unreadProperties['byCode'] ?? null);
        self::assertSame($either, $unreadProperties['byKind'] ?? null);
    }

    public function testAFieldDeclaredAsLiteralsTakesThoseValuesAsAKeyOfAShapeDoes(): void
    {
        $text = static fn (string $name, bool $transforms = false): CollectedFormField => new CollectedFormField(name: $name, formTypeClass: TextType::class, required: false, mapped: true, compound: false, dataClass: null, transformsValue: $transforms);
        $contract = $this->shape("array{locale: Locale, code: 'a'|'b', level: 1|2, mixed: 'a'|1, stamp: 'x'|'y'}");

        $properties = $this->toolWithBody('PUT', [$text('locale'), $text('code'), $text('level'), $text('mixed'), $text('stamp', transforms: true)], $contract, typeAliases: ['Locale' => "'en' | 'fr'"])['inputSchema']['properties'];
        self::assertSame(['type' => 'string', 'enum' => ['en', 'fr']], $properties['locale'] ?? null);
        self::assertSame(['type' => 'string', 'enum' => ['a', 'b']], $properties['code'] ?? null);
        self::assertSame(['type' => 'integer', 'enum' => [1, 2]], $properties['level'] ?? null);
        // A list of them, each.
        $locales = new CollectedFormField(name: 'locales', formTypeClass: 'Symfony\\Component\\Form\\Extension\\Core\\Type\\CollectionType', required: false, mapped: true, compound: true, dataClass: null, entryTypeClass: TextType::class);
        $listed = $this->toolWithBody('PUT', [$locales], $this->shape("array{locales: list<'en'|'fr'>}"))['inputSchema']['properties'];
        self::assertSame(['type' => 'string', 'enum' => ['en', 'fr']], $listed['locales']['items'] ?? null);

        // Of two types, or read through a transformer, which the literals describe the result of:
        // the form's own guess.
        self::assertArrayNotHasKey('enum', $properties['mixed'] ?? []);
        self::assertArrayNotHasKey('enum', $properties['stamp'] ?? []);
    }

    public function testANullAndAUnionOfNullsAreNull(): void
    {
        $spec = new CollectedFormField(name: 'spec', formTypeClass: 'App\\SpecType', required: false, mapped: true, compound: true, dataClass: 'App\\Spec', contract: new ShapeType([
            new ShapeField('cleared', new ScalarType('null'), optional: true),
            new ShapeField('twice', new UnionType([new ScalarType('null'), new ScalarType('null')]), optional: true),
        ]));

        $properties = $this->toolWithBody('PUT', [$spec], new ShapeType([]))['inputSchema']['properties']['spec']['properties'] ?? [];
        self::assertSame(['type' => 'null'], $properties['cleared'] ?? null);
        self::assertSame(['type' => 'null'], $properties['twice'] ?? null);

        // A query string carries no null: a key that is only one can't be said there.
        self::assertSame(['type' => 'object'], $this->toolTaking([$spec], new ShapeType([]))['inputSchema']['properties']['spec'] ?? null);
    }

    public function testANullableMapTakesNullBesideEither(): void
    {
        $spec = new CollectedFormField(name: 'spec', formTypeClass: 'App\\SpecType', required: false, mapped: true, compound: true, dataClass: 'App\\Spec', contract: $this->shape('array{tags: array<array-key, string>|null}'));

        self::assertSame(
            ['anyOf' => [['type' => 'object', 'additionalProperties' => ['type' => 'string']], ['type' => 'array', 'items' => ['type' => 'string']], ['type' => 'null']]],
            $this->toolWithBody('PUT', [$spec], new ShapeType([]))['inputSchema']['properties']['spec']['properties']['tags'],
        );
    }

    public function testAFieldTheContractDoesNotDeclareIsLeftToItsForm(): void
    {
        $text = 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType';
        $fields = [
            $this->scalarField('insisted', $text, required: true),
            $this->scalarField('offered', $text, required: false),
        ];

        // No readable contract at all, and a contract that names neither field: the form decides.
        self::assertSame(['insisted'], $this->toolTaking($fields, contract: null)['inputSchema']['required']);
        self::assertSame(['insisted'], $this->toolTaking($fields, contract: new ShapeType([]))['inputSchema']['required']);
    }

    public function testAScalarIsTheTypeTheContractDeclares(): void
    {
        // A form type's name is a guess at the JSON type: a CheckboxType binds a boolean and says
        // so nowhere in its name, and a custom type says nothing at all.
        $tool = $this->toolTaking(
            fields: [
                $this->scalarField('unscoped', 'Symfony\\Component\\Form\\Extension\\Core\\Type\\CheckboxType', required: true),
                $this->scalarField('page', 'App\\Form\\PageType', required: true),
                $this->scalarField('ratio', 'App\\Form\\RatioType', required: true),
                $this->scalarField('dueFrom', 'App\\Form\\FlexibleDateType', required: true),
                $this->scalarField('search', 'Symfony\\Component\\Form\\Extension\\Core\\Type\\IntegerType', required: true),
                $this->scalarField('tags', 'App\\Form\\CommaSeparatedType', required: true),
            ],
            contract: new ShapeType([
                new ShapeField('unscoped', new ScalarType('bool'), optional: true),
                new ShapeField('page', new ScalarType('positive-int'), optional: true),
                new ShapeField('ratio', new NullableType(new ScalarType('float'), optional: false), optional: true),
                new ShapeField('dueFrom', new ScalarType('string'), optional: true),
                new ShapeField('search', new ScalarType('string'), optional: true),
                // Not a scalar: what a list or a shape looks like is still the form's to say.
                new ShapeField('tags', new ListType(new ScalarType('string')), optional: true),
            ]),
        );

        self::assertSame([
            'unscoped' => ['type' => 'boolean'],
            'page' => ['type' => 'integer'],
            'ratio' => ['type' => 'number'],
            'dueFrom' => ['type' => 'string'],
            'search' => ['type' => 'string'],
            'tags' => ['type' => 'string'],
        ], $tool['inputSchema']['properties']);
    }

    public function testABodyKeyTheContractTypesTOrNullTakesNull(): void
    {
        // An update's "clear this": left out, the field keeps its value; sent as null, it is
        // cleared. The contract says so with `T|null` (a project's preserveNull), where `?T` is a
        // key only ever left out — and a model told the key is a plain string could never send it.
        $fields = [
            $this->scalarField('description', 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextareaType', required: false),
            new CollectedFormField(name: 'priority', formTypeClass: 'Symfony\\Component\\Form\\Extension\\Core\\Type\\IntegerType', required: false, mapped: true, compound: false, dataClass: null, constraints: [new Range(min: 1, max: 5)]),
            new CollectedFormField(name: 'size', formTypeClass: 'Symfony\\Component\\Form\\Extension\\Core\\Type\\EnumType', required: false, mapped: true, compound: false, dataClass: null, choiceValues: ['S', 'M', 'L']),
            $this->scalarField('title', 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType', required: false),
        ];
        $contract = new ShapeType([
            new ShapeField('description', new NullableType(new ScalarType('string'), optional: false), optional: true),
            new ShapeField('priority', new NullableType(new ScalarType('int'), optional: false), optional: true),
            new ShapeField('size', new NullableType(new ScalarType('string'), optional: false), optional: true),
            // `?T`: left out, never sent as null.
            new ShapeField('title', new NullableType(new ScalarType('string'), optional: true), optional: true),
        ]);

        self::assertSame([
            'description' => ['type' => ['string', 'null']],
            'priority' => ['type' => ['integer', 'null'], 'minimum' => 1, 'maximum' => 5],
            'size' => ['type' => ['string', 'null'], 'enum' => ['S', 'M', 'L', null]],
            'title' => ['type' => 'string'],
        ], $this->toolWithBody('PUT', $fields, $contract)['inputSchema']['properties']);
    }

    public function testAUnionWithNullAmongSeveralMembersTakesNullToo(): void
    {
        // `'open'|'closed'|null` and `string|array{…}|null` parse to a union, not a nullable: the
        // null is one member of several, and still a value the contract lets be sent.
        $assignee = new CollectedFormField(
            name: 'assignee',
            formTypeClass: 'App\\EmbeddedPersonType',
            required: false,
            mapped: true,
            compound: true,
            dataClass: 'App\\PersonData',
            children: [$this->scalarField('name', 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType', required: true)],
        );
        $status = new CollectedFormField(name: 'status', formTypeClass: 'Symfony\\Component\\Form\\Extension\\Core\\Type\\ChoiceType', required: false, mapped: true, compound: false, dataClass: null, choiceValues: ['open', 'closed']);
        $contract = (new PhpDocShapeParser())->parse("array{status?: 'open'|'closed'|null, assignee?: string|array{name: string}|null}");
        self::assertInstanceOf(ShapeType::class, $contract);

        $properties = $this->toolWithBody('PUT', [$status, $assignee], $contract)['inputSchema']['properties'];

        self::assertSame(['type' => ['string', 'null'], 'enum' => ['open', 'closed', null]], $properties['status']);
        self::assertSame(['anyOf' => [
            ['type' => 'string'],
            ['type' => 'object', 'properties' => ['name' => ['type' => 'string']], 'required' => ['name']],
            ['type' => 'null'],
        ]], $properties['assignee']);
    }

    public function testAKeyItsValidationRefusesNullDoesNotTakeNull(): void
    {
        // One contract serving a create and an update says `string|null`; the field's NotNull, or a
        // NotBlank that doesn't allow null, still refuses it — so a model told null is fine would
        // be sent back a 422.
        $text = 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType';
        $field = static fn (string $name, array $constraints): CollectedFormField => new CollectedFormField(name: $name, formTypeClass: $text, required: false, mapped: true, compound: false, dataClass: null, constraints: $constraints);
        $fields = [
            $field('name', [new NotBlank()]),
            $field('code', [new NotNull()]),
            $field('notes', [new NotBlank(allowNull: true)]),
        ];
        $contract = (new PhpDocShapeParser())->parse('array{name?: string|null, code?: string|null, notes?: string|null}');
        self::assertInstanceOf(ShapeType::class, $contract);

        $post = $this->toolWithBody('POST', $fields, $contract, clearMissing: true)['inputSchema'];

        self::assertSame(['type' => 'string', 'minLength' => 1], $post['properties']['name']);
        self::assertSame(['type' => 'string', 'minLength' => 1], $post['properties']['code']);
        self::assertSame(['type' => ['string', 'null']], $post['properties']['notes']);
        self::assertSame(['name', 'code'], $post['required']);
    }

    public function testAKeyInsideAShapeTakesNullWhereItsContractSaysSo(): void
    {
        // A field read whole publishes the shape its data class declares; a key in that shape typed
        // `T|null` is one an update clears as much as a top-level one, and `?T` is one left out.
        $address = new CollectedFormField(
            name: 'address',
            formTypeClass: 'App\\AddressType',
            required: false,
            mapped: true,
            compound: true,
            dataClass: 'App\\AddressData',
            contract: (new PhpDocShapeParser())->parse("array{line1: string, line2: string|null, region?: ?string, tags?: list<string|null>, kind?: 'home'|'work'|null}"),
        );

        $body = $this->toolWithBody('PUT', [$address], new ShapeType([]))['inputSchema']['properties']['address'];

        self::assertSame([
            'type' => 'object',
            'properties' => [
                'line1' => ['type' => 'string'],
                'line2' => ['type' => ['string', 'null']],
                'region' => ['type' => 'string'],
                'tags' => ['type' => 'array', 'items' => ['type' => ['string', 'null']]],
                'kind' => ['enum' => ['home', 'work', null]],
            ],
            'required' => ['line1', 'line2'],
        ], $body);

        // A query string carries no null, however the shape types its keys.
        $query = $this->toolTaking([$address], new ShapeType([]))['inputSchema']['properties']['address'];
        self::assertSame(['type' => 'string'], $query['properties']['line2']);
        self::assertSame(['type' => 'string'], $query['properties']['tags']['items']);
        self::assertSame(['enum' => ['home', 'work']], $query['properties']['kind']);
    }

    public function testAKeyWhoseValueIsQuestionMarkTIsOptionalAsItsTypeScriptIs(): void
    {
        // `product: ?string` is emitted `product?: string` — left off when null — so the tool must
        // not require what the typed client may leave out.
        $tool = $this->toolTaking(
            fields: [$this->scalarField('product', 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType', required: true)],
            contract: (new PhpDocShapeParser())->parse('array{product: ?string}'),
        );

        self::assertArrayNotHasKey('required', $tool['inputSchema']);
    }

    public function testAQueryKeyTypedTOrNullStaysItsTypeForAQueryStringCannotSendNull(): void
    {
        $tool = $this->toolTaking(
            fields: [$this->scalarField('ratio', 'App\\Form\\RatioType', required: false)],
            contract: new ShapeType([new ShapeField('ratio', new NullableType(new ScalarType('float'), optional: false), optional: true)]),
        );

        self::assertSame(['type' => 'number'], $tool['inputSchema']['properties']['ratio']);
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function routeRequirements(): iterable
    {
        // Published: what reads the same, and compiles, as Unicode-mode ECMA-262 — anchored, since
        // JSON Schema's `pattern` matches anywhere and a route matches its segment whole.
        yield 'a code' => ['[A-Z]{1,5}-[0-9]+', '^(?:[A-Z]{1,5}-[0-9]+)$'];
        yield 'a uuid' => ['[0-9a-f]{8}-[0-9a-f]{4}-[13-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}', '^(?:[0-9a-f]{8}-[0-9a-f]{4}-[13-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12})$'];
        yield 'digits' => ['\d{4}', '^(?:\d{4})$'];
        yield 'a group and an alternation' => ['(?:draft|live)-\d+', '^(?:(?:draft|live)-\d+)$'];
        yield 'escaped syntax' => ['v\d+\.\d+', '^(?:v\d+\.\d+)$'];
        yield 'a dash at a class edge' => ['[a-z0-9-]+', '^(?:[a-z0-9-]+)$'];
        // As the router holds it — the collector has taken the anchors off, once — so an escaped
        // dollar at its end is the character, not an anchor to strip again.
        yield 'an escaped dollar at the end' => ['a\$', '^(?:a\$)$'];
        yield 'a lazy quantifier' => ['[a-z]+?x', '^(?:[a-z]+?x)$'];
        yield 'an open-ended count' => ['\d{2,}', '^(?:\d{2,})$'];
        yield 'a dash first and last in a class' => ['[-a-z][a-z-]', '^(?:[-a-z][a-z-])$'];
        yield 'an escaped dash and a class escape in a class' => ['[\-\d_]+', '^(?:[\-\d_]+)$'];
        yield 'a backspace in a class' => ['[\b]', '^(?:[\b])$'];
        yield 'an empty alternative' => ['(?:a|)b', '^(?:(?:a|)b)$'];

        // Not published: PCRE's, or an error in Unicode mode, or a different rule there.
        yield 'an inline flag' => ['(?i)[a-z]+', null];
        yield 'a lookbehind' => ['(?<!x)y', null];
        yield 'a possessive quantifier' => ['a++', null];
        yield 'an escaped underscore' => ['user\_[a-z]+', null];
        yield 'an escaped dash outside a class' => ['[A-Z]+\-[0-9]+', null];
        yield 'a backreference' => ['(a)\1', null];
        yield 'an octal escape' => ['\012', null];
        yield 'a range from a class escape' => ['[\w-\.]+', null];
        yield 'a lone brace' => ['{[a-z]+}', null];
        yield 'an open-ended brace' => ['a{,3}', null];
        yield 'a POSIX class' => ['[[:alpha:]]+', null];
        yield 'a negated POSIX class' => ['[^[:space:]]+', null];
        yield 'a POSIX class mid-bracket' => ['[a-z[:digit:]]+', null];
        yield 'a Unicode property' => ['\p{L}+', null];
        yield 'a hex escape PCRE-style' => ['\x{41}', null];
        // \s takes NBSP and U+2028 in Unicode-mode ECMA, not in PCRE; PCRE's \v is every vertical
        // space, ECMA's only U+000B.
        yield 'whitespace' => ['\S+', null];
        yield 'vertical space' => ['[^\v]+', null];
        // A route's dot matches a newline (Symfony compiles with `s`); ECMA's never does.
        yield 'a dot' => ['a.b', null];
        // Resolved by the router from the container: the literal text is not the rule.
        yield 'a container parameter' => ['%app.locales%', null];
        yield 'an env placeholder' => ['%env(LOCALES)%', null];
        yield 'non-ASCII' => ['[a-zé]+', null];
        yield 'a count out of order' => ['a{5,2}', null];
        yield 'a range out of order' => ['[z-a]', null];
        yield 'an empty class' => ['[]a]', null];
        yield 'an empty negated class' => ['[^]a]', null];
        yield 'a quantifier on a quantifier' => ['a**', null];
        yield 'a quantifier on a word boundary' => ['\b+', null];
        yield 'a quantifier with nothing before it' => ['*a', null];
        yield 'a quantifier at a group start' => ['(*a)', null];
        yield 'an unclosed group' => ['(a', null];
        yield 'an unopened group' => ['a)', null];
        yield 'a lookahead' => ['(?=a)b', null];
        yield 'a range to a class escape' => ['[a-\d]', null];
        yield 'an unclosed class' => ['[a-z', null];
        yield 'a trailing backslash' => ['a\\', null];
    }

    #[DataProvider('routeRequirements')]
    public function testAStringPathSegmentPublishesItsRouteRequirementOnlyWhereJsonSchemaReadsItTheSame(string $requirement, ?string $pattern): void
    {
        // A route without `utf8`: its requirement is matched byte by byte, as ECMA would match it
        // only where nothing in it can match a byte of a multibyte character.
        $schema = $this->pathTool([new CollectedPathParam('segment', 'string', $requirement, utf8: false)])['segment'];

        self::assertSame(null === $pattern ? ['type' => 'string'] : ['type' => 'string', 'pattern' => $pattern], $schema);
    }

    /**
     * @return iterable<string, array{string, ?bool, ?string}>
     */
    public static function utf8Requirements(): iterable
    {
        // Without `utf8` PCRE matches bytes: what can match a byte of a multibyte character — a
        // negated class, \D, \W — reads differently from ECMA, which matches code points.
        yield 'bytes: a negated class' => ['[^/]+', false, null];
        yield 'bytes: \W' => ['a\Wb', false, null];
        yield 'bytes: digits' => ['\d{4}', false, '^(?:\d{4})$'];
        // With it, PCRE's \d \w \b are Unicode (UCP); ECMA's stay ASCII.
        yield 'utf8: a negated class' => ['[^/]+', true, '^(?:[^/]+)$'];
        // With it, PCRE's \d \w are Unicode (UCP), ECMA's ASCII: published as the ASCII sets, which
        // take fewer, never one the router refuses; a negated class holding one would take more.
        yield 'utf8: digits' => ['\d{4}', true, '^(?:[0-9]{4})$'];
        yield 'utf8: a word' => ['\w+', true, '^(?:[A-Za-z0-9_]+)$'];
        yield 'utf8: digits in a negated class' => ['[^\d]+', true, null];
        yield 'utf8: ASCII ranges' => ['[a-z0-9]+', true, '^(?:[a-z0-9]+)$'];
        // Not stated on the route — the router's default decides — so only what reads the same both ways.
        yield 'unknown: a negated class' => ['[^/]+', null, null];
        yield 'unknown: digits' => ['\d{4}', null, '^(?:[0-9]{4})$'];
        yield 'unknown: a boundary' => ['\bx', null, null];
        yield 'unknown: ASCII ranges' => ['[a-z0-9]+', null, '^(?:[a-z0-9]+)$'];
    }

    #[DataProvider('utf8Requirements')]
    public function testARouteRequirementReadsAsItsUtf8OptionMatchesIt(string $requirement, ?bool $utf8, ?string $pattern): void
    {
        $schema = $this->pathTool([new CollectedPathParam('segment', 'string', $requirement, utf8: $utf8)])['segment'];

        self::assertSame(null === $pattern ? ['type' => 'string'] : ['type' => 'string', 'pattern' => $pattern], $schema);
    }

    public function testANumberOrUnrequiredSegmentHasNoPattern(): void
    {
        self::assertSame(
            ['checkNumber' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 9007199254740991], 'anything' => ['type' => 'string']],
            $this->pathTool([new CollectedPathParam('checkNumber', 'number', '[0-9]+'), new CollectedPathParam('anything', 'string')]),
        );
    }

    public function testANumberSegmentHoldsToWhatItsRequirementMatches(): void
    {
        // The router takes `1` but not `1.5` for `[0-9]+`: an integer, and not `-1`, at least 0 — and
        // one a JSON client writes exactly, digit for digit: past 2^53 it writes one near it, from
        // 1e21 in exponent form, which the router matches as neither.
        $properties = $this->pathTool([
            new CollectedPathParam('digits', 'number', '\\d+'),
            new CollectedPathParam('positive', 'number', '[1-9][0-9]*'),
            new CollectedPathParam('signed', 'number', '-?[0-9]+'),
            new CollectedPathParam('decimal', 'number', '[0-9]+(?:\\.[0-9]+)?'),
            new CollectedPathParam('any', 'number'),
        ]);

        self::assertSame(['type' => 'integer', 'minimum' => 0, 'maximum' => 9007199254740991], $properties['digits']);
        self::assertSame(['type' => 'integer', 'minimum' => 1, 'maximum' => 9007199254740991], $properties['positive']);
        self::assertSame(['type' => 'integer', 'minimum' => -9007199254740991, 'maximum' => 9007199254740991], $properties['signed']);
        // A decimal is the string it is: a number a client writes in exponent form (`1e-7`), the
        // router doesn't match.
        self::assertSame(['type' => 'string', 'pattern' => '^(?:[0-9]+(?:\.[0-9]+)?)$'], $properties['decimal']);
        self::assertSame(['type' => 'number'], $properties['any']);
    }

    public function testANumberSegmentOnARouteLeavingUtf8ToTheRouterIsItsAsciiPattern(): void
    {
        // A route leaving `utf8` to the router's default may read `\\d` as any Unicode digit: the
        // pattern says ASCII digits, which take fewer, so `42` for `\\d{4}`, 0 for `-?[1-9]\\d*`
        // and `1e-7` for a decimal are refused as the router refuses them.
        $properties = $this->pathTool([
            new CollectedPathParam('year', 'number', '\\d{4}'),
            new CollectedPathParam('short', 'number', '\\d{1,4}'),
            new CollectedPathParam('nonzero', 'number', '-?[1-9]\\d*'),
            new CollectedPathParam('either', 'number', '\\d+|x'),
            new CollectedPathParam('decimal', 'number', '-?[1-9]\\d*(?:\\.\\d+)?'),
        ]);

        self::assertSame(['type' => 'string', 'pattern' => '^(?:[0-9]{4})$'], $properties['year']);
        self::assertSame(['type' => 'string', 'pattern' => '^(?:[0-9]{1,4})$'], $properties['short']);
        self::assertSame(['type' => 'string', 'pattern' => '^(?:-?[1-9][0-9]*)$'], $properties['nonzero']);
        self::assertSame(['type' => 'string', 'pattern' => '^(?:[0-9]+|x)$'], $properties['either']);
        self::assertSame(['type' => 'string', 'pattern' => '^(?:-?[1-9][0-9]*(?:\\.[0-9]+)?)$'], $properties['decimal']);
    }

    public function testAKeyTakingARecordsIdOrNoneTakesNullWhateverItsFieldsRefuse(): void
    {
        // `assignee` takes an id, the fields to make one, or null for none. Its form reads what is
        // sent before it is submitted, so a null is the "none" it declares, which submits none of
        // its fields: `name`'s NotBlank holds nothing against it. Its own NotNull would.
        $name = new CollectedFormField(name: 'name', formTypeClass: 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType', required: true, mapped: true, compound: false, dataClass: null, constraints: [new NotBlank()], formConstraints: [new NotBlank()]);
        $assignee = static fn (array $constraints): CollectedFormField => new CollectedFormField(name: 'assignee', formTypeClass: 'App\\PersonType', required: false, mapped: true, compound: true, dataClass: 'App\\Person', children: [$name], constraints: $constraints);
        $contract = $this->shape('array{assignee?: string|array{name: string}|null}');

        self::assertContains(['type' => 'null'], $this->toolWithBody('PUT', [$assignee([])], $contract)['inputSchema']['properties']['assignee']['anyOf']);
        self::assertNotContains(['type' => 'null'], $this->toolWithBody('PUT', [$assignee([new NotNull()])], $contract)['inputSchema']['properties']['assignee']['anyOf']);
    }

    public function testAStringWhoseBlankIsRefusedRefusesAnEmptyOne(): void
    {
        // A PATCH may leave `title` out, but `""` sent for it is submitted as its blank, which its
        // NotBlank refuses: at least one character.
        $title = new CollectedFormField(name: 'title', formTypeClass: 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType', required: false, mapped: true, compound: false, dataClass: null, constraints: [new NotBlank()]);

        self::assertSame(['type' => 'string', 'minLength' => 1], $this->toolWithBody('PATCH', [$title], $this->shape('array{title?: string}'))['inputSchema']['properties']['title']);
    }

    public function testANumberSegmentWhoseRequirementIsNoUnboundedIntegerIsItsPattern(): void
    {
        // `\\d{1,4}` takes no 10000, `[2-9]\\d*` no 1: as the string the router matches, which says
        // so; a `%…%` placeholder, which the router resolves, can't be read here at all.
        $properties = $this->pathTool([
            new CollectedPathParam('short', 'number', '\\d{1,4}', false),
            new CollectedPathParam('from2', 'number', '[2-9]\\d*', false),
            new CollectedPathParam('placeholder', 'number', '%app.id%'),
            new CollectedPathParam('capped', 'number', '[0-9]{1,15}', false),
            new CollectedPathParam('no5', 'number', '\\d*[0-46-9]', false),
            new CollectedPathParam('no5s', 'number', '[0-46-9]\\d*', false),
            new CollectedPathParam('nonzero', 'number', '-?[1-9]\\d*', false),
        ]);

        self::assertSame(['type' => 'string', 'pattern' => '^(?:\\d{1,4})$'], $properties['short']);
        self::assertSame(['type' => 'string', 'pattern' => '^(?:[2-9]\\d*)$'], $properties['from2']);
        self::assertSame(['type' => 'number'], $properties['placeholder']);
        self::assertSame(['type' => 'string', 'pattern' => '^(?:[0-9]{1,15})$'], $properties['capped'], 'A ceiling past twelve digits is a ceiling');
        // Each takes every value a sample of them would try, and not 5, 50 or 0.
        self::assertSame(['type' => 'string', 'pattern' => '^(?:\\d*[0-46-9])$'], $properties['no5']);
        self::assertSame(['type' => 'string', 'pattern' => '^(?:[0-46-9]\\d*)$'], $properties['no5s']);
        self::assertSame(['type' => 'string', 'pattern' => '^(?:-?[1-9]\\d*)$'], $properties['nonzero']);
    }

    /**
     * @return iterable<string, array{list<Constraint>, ?string}>
     */
    public static function regexConstraints(): iterable
    {
        // PCRE's `$` also matches before a final newline (no D flag), so the published rule allows
        // one; with D it doesn't.
        yield 'anchored' => [[new Regex('/^[A-Z]{1,5}$/')], '^(?:[A-Z]{1,5})\n?$'];
        yield 'anchored, D' => [[new Regex('/^[A-Z]{1,5}$/D')], '^(?:[A-Z]{1,5})$'];
        yield 'a grouped alternation' => [[new Regex('/^(none|[A-Z]{1,5}-G[0-9]+)$/')], '^(?:(none|[A-Z]{1,5}-G[0-9]+))\n?$'];
        yield 'another delimiter' => [[new Regex('#^[a-z]+/[a-z]+$#')], '^(?:[a-z]+/[a-z]+)\n?$'];
        yield 'an escaped delimiter' => [[new Regex('/^[a-z]+\/[a-z]+$/D')], '^(?:[a-z]+\/[a-z]+)$'];
        yield 'escaped syntax' => [[new Regex('/^[a-z]+\.[a-z]+$/D')], '^(?:[a-z]+\.[a-z]+)$'];
        yield 'the Unicode flag' => [[new Regex('/^[a-z]+$/uD')], '^(?:[a-z]+)$'];
        // Without `u` PCRE matches bytes; with it, its \d \w \b are Unicode. Each is published only
        // where it reads the same as ECMA's code points and ASCII classes.
        yield 'bytes: digits' => [[new Regex('/^\d{4}$/D')], '^(?:\d{4})$'];
        yield 'bytes: a word' => [[new Regex('/^\w+$/D')], '^(?:\w+)$'];
        yield 'bytes: a negated class' => [[new Regex('/^[^<>]{1,3}$/')], null];
        yield 'bytes: \W' => [[new Regex('/^\W$/')], null];
        yield 'bytes: \D' => [[new Regex('/^\D+$/')], null];
        yield 'utf8: a negated class' => [[new Regex('/^[^<>]{1,3}$/uD')], '^(?:[^<>]{1,3})$'];
        yield 'utf8: a word' => [[new Regex('/^\w+$/u')], '^(?:[A-Za-z0-9_]+)\n?$'];
        yield 'utf8: digits' => [[new Regex('/^\d{4}$/u')], '^(?:[0-9]{4})\n?$'];
        yield 'utf8: a word boundary' => [[new Regex('/^a\b$/u')], null];
        yield 'bracket delimiters' => [[new Regex('{^[a-z]+$}')], '^(?:[a-z]+)\n?$'];
        yield 'an escaped delimiter that is no syntax' => [[new Regex('#^a\#b$#D')], '^(?:a#b)$'];
        // PCRE reads the body as written, escaped delimiter and all: `\-` stays a literal dash in a
        // class, as Unicode mode reads it too, and `\,` a literal comma, which Unicode mode refuses —
        // where unescaping would make a range or a quantifier of them.
        yield 'a dash delimiter, escaped in a class' => [[new Regex('-^[a\-z]+$-D')], '^(?:[a\-z]+)$'];
        yield 'a comma delimiter, escaped in a count' => [[new Regex(',^a{2\,3}$,D')], null];
        yield 'an escaped backslash before the end' => [[new Regex('/^a\\\\$/D')], '^(?:a\\\\)$'];

        // Matched anywhere in PCRE; padding it with `.*` would refuse a newline PCRE crosses.
        yield 'unanchored' => [[new Regex('/[a-z]+-[a-z]+/')], null];
        yield 'anchored at the start only' => [[new Regex('/^abc/')], null];
        yield 'anchored at the end only' => [[new Regex('/abc$/')], null];
        yield 'an escaped dollar, not an anchor' => [[new Regex('/^\d+\$/')], null];
        // `^a|b$` is `(^a)|(b$)`; wrapped whole it would be another rule.
        yield 'an alternation outside any group' => [[new Regex('/^a|b$/')], null];
        yield 'a case flag' => [[new Regex('/^[a-z]+$/i')], null];
        yield 'whitespace' => [[new Regex('/^\S+$/')], null];
        yield 'a dot' => [[new Regex('/^a.b$/')], null];
        // The validator matches the normalised value; the client would check what is sent.
        yield 'a normaliser' => [[new Regex(pattern: '/^[A-Z]{2,5}$/', normalizer: 'trim')], null];
        yield 'must not match' => [[new Regex(pattern: '/^[0-9]+$/', match: false)], null];
        // Both must hold, which one `pattern` cannot say.
        yield 'two' => [[new Regex('/^[A-Z]+$/'), new Regex('/^.{2,5}$/')], null];
        // A rule nested where it always holds — in a sequence, in a project's compound rule — is the
        // field's as much as one written beside the others; one among alternatives may not hold.
        yield 'one, in a sequence' => [[new Sequentially([new Regex('/^[A-Z]{1,5}$/D')])], '^(?:[A-Z]{1,5})$'];
        yield 'one, in a compound rule' => [[new NoteCode()], '^(?:[A-Z]+)$'];
        yield 'two, one of them in a sequence' => [[new Regex('/^[A-Z]+$/D'), new Sequentially([new Regex('/^[A-Z]{2,5}$/D')])], null];
        yield 'two, one of them among alternatives' => [[new Regex('/^[A-Z]+$/D'), new AtLeastOneOf([new Regex('/^[0-9]+$/D'), new Length(max: 3)])], null];
        yield 'one, among alternatives' => [[new AtLeastOneOf([new Regex('/^[A-Z]+$/D'), new Length(max: 3)])], null];
        yield 'a letter for a delimiter' => [[new Regex('a^b$a')], null];
        // A range may start at a dash; one out of order compiles in neither dialect.
        yield 'a range from a dash' => [[new Regex('/^[--0]+$/D')], '^(?:[--0]+)$'];
        yield 'a range from a dash, out of order' => [[new Regex('/^[--!]+$/D')], null];
        yield 'an extended flag' => [[new Regex('/^[a-z]+$/x')], null];
    }

    /**
     * @param list<Constraint> $constraints
     */
    #[DataProvider('regexConstraints')]
    public function testAStringsRegexConstraintIsItsPatternOnlyWhereJsonSchemaReadsItTheSame(array $constraints, ?string $pattern): void
    {
        // Untrimmed and refused blank, the value the Regex sees is the one sent: the pattern is the
        // rule alone — or, with none, the one character a blank refused takes. Trimming and blank
        // values are testAStringsRegexAllowsWhatTheFormAndValidatorAllow.
        $field = new CollectedFormField(
            name: 'code',
            formTypeClass: 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType',
            required: false,
            mapped: true,
            compound: false,
            dataClass: null,
            constraints: [...$constraints, new NotBlank()],
            trim: false,
        );

        $schema = $this->toolWithBody('PUT', [$field], new ShapeType([]))['inputSchema']['properties']['code'];

        self::assertSame(null === $pattern ? ['type' => 'string', 'minLength' => 1] : ['type' => 'string', 'pattern' => $pattern], $schema);
    }

    /**
     * @return iterable<string, array{bool, list<Constraint>, string, ?string}>
     */
    public static function normalisedValues(): iterable
    {
        // The form trims what it is sent (`trim`, on by default) before the Regex sees it. The
        // pattern is the rule as it reads the trimmed value: a padded value the server would trim
        // is refused, which costs a caller nothing, and the pattern needs nothing — no `\p{…}` —
        // that only Unicode-mode regex reads. A blank value the form hands on as null, trimmed or
        // not: the Regex lets that through, and only a NotNull or a NotBlank that doesn't allow
        // null refuses it.
        yield 'trimmed, blank allowed' => [true, [], '/^[A-Z]{2,5}$/', '^(?:[A-Z]{2,5})?$'];
        yield 'trimmed, NotBlank' => [true, [new NotBlank()], '/^[A-Z]{2,5}$/', '^(?:[A-Z]{2,5})$'];
        yield 'trimmed, NotNull' => [true, [new NotNull()], '/^[A-Z]{2,5}$/', '^(?:[A-Z]{2,5})$'];
        yield 'trimmed, NotBlank allowing null' => [true, [new NotBlank(allowNull: true)], '/^[A-Z]{2,5}$/', '^(?:[A-Z]{2,5})?$'];
        // Trimmed, PCRE's `$` has no final newline left to allow.
        yield 'trimmed, D' => [true, [new NotBlank()], '/^[A-Z]{2,5}$/D', '^(?:[A-Z]{2,5})$'];
        yield 'as sent, blank allowed' => [false, [], '/^[A-Z]{2,5}$/', '^(?:(?:[A-Z]{2,5})\n?)?$'];
        yield 'as sent, blank allowed, D' => [false, [], '/^[A-Z]{2,5}$/D', '^(?:[A-Z]{2,5})?$'];
        yield 'as sent, NotBlank' => [false, [new NotBlank()], '/^[A-Z]{2,5}$/', '^(?:[A-Z]{2,5})\n?$'];
        yield 'as sent, NotNull' => [false, [new NotNull()], '/^[A-Z]{2,5}$/', '^(?:[A-Z]{2,5})\n?$'];
        yield 'as sent, NotBlank allowing null' => [false, [new NotBlank(allowNull: true)], '/^[A-Z]{2,5}$/', '^(?:(?:[A-Z]{2,5})\n?)?$'];
        // A rule that can match what the form trims can't be told apart from the padding: no
        // pattern, and the one character its NotBlank's blank takes.
        yield 'trimmed, the rule matches a space' => [true, [new NotBlank()], '/^[a-z ]+$/', null];
        yield 'trimmed, the rule matches a tab' => [true, [new NotBlank()], '/^a\tb$/', null];
        yield 'trimmed, the rule has a negated class' => [true, [new NotBlank()], '/^[^<>]+$/u', null];
        yield 'as sent, the rule matches a space' => [false, [new NotBlank()], '/^[a-z ]+$/', '^(?:[a-z ]+)\n?$'];
    }

    /**
     * @param list<Constraint> $constraints
     */
    #[DataProvider('normalisedValues')]
    public function testAStringsRegexAllowsWhatTheFormAndValidatorAllow(bool $trim, array $constraints, string $regex, ?string $pattern): void
    {
        $field = new CollectedFormField(
            name: 'code',
            formTypeClass: 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType',
            required: false,
            mapped: true,
            compound: false,
            dataClass: null,
            constraints: [new Regex($regex), ...$constraints],
            trim: $trim,
        );

        $schema = $this->toolWithBody('PUT', [$field], new ShapeType([]))['inputSchema']['properties']['code'];

        self::assertSame(null === $pattern ? ['type' => 'string', 'minLength' => 1] : ['type' => 'string', 'pattern' => $pattern], $schema);
    }

    /**
     * @return iterable<string, array{list<Constraint>, string}>
     */
    public static function emptyStringValues(): iterable
    {
        // A text field whose `empty_data` is '' keeps a blank value a string: the Regex lets ''
        // through, so does a NotNull, and any NotBlank refuses it.
        yield 'nothing else' => [[], '^(?:[A-Z]+)?$'];
        yield 'NotNull' => [[new NotNull()], '^(?:[A-Z]+)?$'];
        yield 'NotBlank' => [[new NotBlank()], '^(?:[A-Z]+)$'];
        yield 'NotBlank allowing null' => [[new NotBlank(allowNull: true)], '^(?:[A-Z]+)$'];
    }

    /**
     * @param list<Constraint> $constraints
     */
    #[DataProvider('emptyStringValues')]
    public function testABlankValueKeptAnEmptyStringIsAllowedWhereItsConstraintsTakeOne(array $constraints, string $pattern): void
    {
        $field = new CollectedFormField(name: 'code', formTypeClass: 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType', required: false, mapped: true, compound: false, dataClass: null, constraints: [new Regex('/^[A-Z]+$/'), ...$constraints], blankValue: '');

        self::assertSame(['type' => 'string', 'pattern' => $pattern], $this->toolWithBody('PUT', [$field], new ShapeType([]))['inputSchema']['properties']['code']);
    }

    public function testAFieldThatKeepsABlankStringIsRequiredAndTakesNoNullWhereANotBlankRefusesIt(): void
    {
        // Left out or sent as null, it reaches validation as '' — which NotBlank(allowNull: true)
        // refuses, though it would let a null through.
        $text = 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType';
        $title = new CollectedFormField(name: 'title', formTypeClass: $text, required: false, mapped: true, compound: false, dataClass: null, constraints: [new NotBlank(allowNull: true)], blankValue: '');
        $note = new CollectedFormField(name: 'note', formTypeClass: $text, required: false, mapped: true, compound: false, dataClass: null, constraints: [new NotNull()], blankValue: '');
        $contract = (new PhpDocShapeParser())->parse('array{title?: string|null, note?: string|null}');
        self::assertInstanceOf(ShapeType::class, $contract);

        $tool = $this->toolWithBody('POST', [$title, $note], $contract, clearMissing: true);
        self::assertSame(['title'], $tool['inputSchema']['required']);
        self::assertSame(['type' => 'string', 'minLength' => 1], $tool['inputSchema']['properties']['title']);
        // A NotNull takes the '' a null becomes.
        self::assertSame(['type' => ['string', 'null']], $tool['inputSchema']['properties']['note']);
    }

    /**
     * @return iterable<string, array{mixed, Constraint, bool}>
     */
    public static function blankValues(): iterable
    {
        // A field left out of a request or sent null reaches validation as its form makes it: a
        // collection's or a multiple choice's an empty list, a checkbox's false, a text field's that
        // keeps a blank a string ''. Each refused by more than a NotNull or a NotBlank.
        yield 'an empty list, a NotBlank allowing null' => [[], new NotBlank(allowNull: true), true];
        yield 'an empty list, a Count' => [[], new Count(min: 1), true];
        yield 'an empty list, a NotNull' => [[], new NotNull(), false];
        yield 'an unticked checkbox, a NotBlank allowing null' => [false, new NotBlank(allowNull: true), true];
        yield 'an unticked checkbox, an IsTrue' => [false, new IsTrue(), true];
        yield 'an unticked checkbox, a NotNull' => [false, new NotNull(), false];
        yield "'', a Length" => ['', new Length(min: 1), true];
        yield "'', a Choice" => ['', new Choice(choices: ['open', 'closed']), true];
        yield 'null, a Length' => [null, new Length(min: 1), false];
        yield 'null, a NotBlank allowing it' => [null, new NotBlank(allowNull: true), false];
    }

    #[DataProvider('blankValues')]
    public function testWhatAFieldsConstraintsAreAskedAboutIsTheBlankItsFormMakes(mixed $blank, Constraint $constraint, bool $refused): void
    {
        $field = new CollectedFormField(name: 'value', formTypeClass: 'App\\ValueType', required: false, mapped: true, compound: false, dataClass: null, constraints: [$constraint], blankValue: $blank);

        $tool = $this->toolWithBody('POST', [$field], $this->shape('array{value?: string|null}'), clearMissing: true);
        // A request that makes something can't go without what its form refuses blank; and a null
        // sent is that same blank, published only where it is taken.
        self::assertSame($refused ? ['value'] : [], $tool['inputSchema']['required'] ?? []);
        self::assertSame($refused ? 'string' : ['string', 'null'], $tool['inputSchema']['properties']['value']['type']);
    }

    public function testAnEntrysBlankIsTheOneItsFormMakesToo(): void
    {
        $collection = 'Symfony\\Component\\Form\\Extension\\Core\\Type\\CollectionType';
        $checkbox = 'Symfony\\Component\\Form\\Extension\\Core\\Type\\CheckboxType';
        $flags = new CollectedFormField(name: 'flags', formTypeClass: $collection, required: false, mapped: true, compound: true, dataClass: null, entryTypeClass: $checkbox, entryConstraints: [new NotBlank(allowNull: true)], entryBlankValue: false);

        $body = $this->toolWithBody('PUT', [$flags], $this->shape('array{flags?: list<bool|null>}'))['inputSchema']['properties'];
        self::assertSame(['type' => 'boolean'], $body['flags']['items']);
    }

    public function testAConstraintNestedWhereItAlwaysHoldsIsHeldToo(): void
    {
        // A sequence's NotBlank refuses a blank as much as one written beside it; and its Length
        // bounds the value as much.
        $text = 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType';
        $name = new CollectedFormField(name: 'name', formTypeClass: $text, required: false, mapped: true, compound: false, dataClass: null, constraints: [new Sequentially([new NotBlank(), new Length(max: 40)])]);
        $code = new CollectedFormField(name: 'code', formTypeClass: $text, required: false, mapped: true, compound: false, dataClass: null, constraints: [new NoteCode()], trim: false);

        $tool = $this->toolWithBody('POST', [$name, $code], $this->shape('array{name?: string|null, code?: string|null}'), clearMissing: true);
        self::assertSame(['name', 'code'], $tool['inputSchema']['required']);
        self::assertSame(['type' => 'string', 'maxLength' => 40, 'minLength' => 1], $tool['inputSchema']['properties']['name']);
        self::assertSame(['type' => 'string', 'pattern' => '^(?:[A-Z]+)$'], $tool['inputSchema']['properties']['code']);
    }

    public function testARefusedBlankIsRefusedThoughTheRuleMatchesIt(): void
    {
        // NotBlank refuses '', which `^[A-Z]*$` matches: the schema refuses it as the server does —
        // with a minimum length, not a lookahead, which RE2 and the interoperable subset don't read.
        $text = 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType';
        $code = new CollectedFormField(name: 'code', formTypeClass: $text, required: false, mapped: true, compound: false, dataClass: null, constraints: [new NotBlank(), new Regex('/^[A-Z]*$/D')]);
        $raw = new CollectedFormField(name: 'raw', formTypeClass: $text, required: false, mapped: true, compound: false, dataClass: null, constraints: [new NotBlank(), new Regex('/^[A-Z]*$/')], trim: false);
        $long = new CollectedFormField(name: 'long', formTypeClass: $text, required: false, mapped: true, compound: false, dataClass: null, constraints: [new NotBlank(), new Length(min: 3), new Regex('/^[A-Z]*$/D')]);

        $properties = $this->toolWithBody('POST', [$code, $raw, $long], $this->shape('array{code?: string, raw?: string, long?: string}'))['inputSchema']['properties'];
        self::assertSame(['type' => 'string', 'minLength' => 1, 'pattern' => '^(?:[A-Z]*)$'], $properties['code']);
        self::assertSame(['type' => 'string', 'minLength' => 1, 'pattern' => '^(?:[A-Z]*)\\n?$'], $properties['raw']);
        self::assertSame(['type' => 'string', 'minLength' => 3, 'pattern' => '^(?:[A-Z]*)$'], $properties['long'], 'A longer minimum holds');
    }

    public function testABlankTheServerTakesIsTakenThoughALengthBoundsTheRest(): void
    {
        // '' is submitted null, which Length skips: a minimum holds the values that aren't blank.
        $text = 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType';
        $code = new CollectedFormField(name: 'code', formTypeClass: $text, required: false, mapped: true, compound: false, dataClass: null, constraints: [new Length(min: 3), new Regex('/^[A-Z]+$/D')]);
        $named = new CollectedFormField(name: 'named', formTypeClass: $text, required: false, mapped: true, compound: false, dataClass: null, constraints: [new NotBlank(), new Length(min: 3)]);
        $short = new CollectedFormField(name: 'short', formTypeClass: $text, required: false, mapped: true, compound: false, dataClass: null, constraints: [new Length(min: 0, max: 5)]);

        $properties = $this->toolWithBody('PUT', [$code, $named, $short], $this->shape('array{code?: string, named?: string, short?: string}'))['inputSchema']['properties'];
        self::assertSame(['type' => 'string', 'anyOf' => [['maxLength' => 0], ['minLength' => 3]], 'pattern' => '^(?:[A-Z]+)?$'], $properties['code']);
        self::assertSame(['type' => 'string', 'minLength' => 3], $properties['named'], 'Its blank refused, a minimum plain');
        self::assertSame(['type' => 'string', 'minLength' => 0, 'maxLength' => 5], $properties['short'], 'A minimum of none refuses no blank');
    }

    public function testANullTheUnionHasIsAllowedOnce(): void
    {
        // `Status|null`, Status a union with null among its members: one null in the enum — and one
        // among the alternatives of a union of types.
        $spec = new CollectedFormField(name: 'spec', formTypeClass: 'App\\SpecType', required: false, mapped: true, compound: true, dataClass: 'App\\Spec', contract: new ShapeType([
            new ShapeField('status', new NullableType(new UnionType([new LiteralType('open'), new LiteralType('closed'), new ScalarType('null')]), optional: false), optional: false),
            new ShapeField('ref', new NullableType(new UnionType([new ScalarType('string'), new ScalarType('int'), new ScalarType('null')]), optional: false), optional: false),
        ]));

        $properties = $this->toolWithBody('PUT', [$spec], new ShapeType([]))['inputSchema']['properties']['spec']['properties'];
        self::assertSame(['enum' => ['open', 'closed', null]], $properties['status']);
        self::assertSame(['anyOf' => [['type' => 'string'], ['type' => 'integer'], ['type' => 'null']]], $properties['ref']);
    }

    public function testAKeyValuedAnOptionalAliasOfANullableScalarIsThatScalar(): void
    {
        // `pinned: ?MaybeFlag`, `MaybeFlag` an alias of `bool|null`, read through: a boolean, taking
        // null, whatever the form type's name guesses.
        $pinned = new CollectedFormField(name: 'pinned', formTypeClass: 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType', required: false, mapped: true, compound: false, dataClass: null);
        $contract = new ShapeType([new ShapeField('pinned', new NullableType(new NullableType(new ScalarType('bool'), optional: false), optional: true), optional: false)]);

        self::assertSame(['type' => ['boolean', 'null']], $this->toolWithBody('PUT', [$pinned], $contract)['inputSchema']['properties']['pinned']);

        // And `?MaybeRef`, `MaybeRef = Ref|null` and `Ref = string|array{name: string}`: still the id
        // or the object. `?MaybeFlags`, `MaybeFlags = list<bool>|null`: still a list of booleans.
        $artefact = new CollectedFormField(name: 'artefact', formTypeClass: 'App\\EmbeddedArtefactType', required: false, mapped: true, compound: true, dataClass: 'App\\ArtefactData', children: [$this->scalarField('name', 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType', required: true)]);
        $flags = new CollectedFormField(name: 'flags', formTypeClass: 'Symfony\\Component\\Form\\Extension\\Core\\Type\\CollectionType', required: false, mapped: true, compound: true, dataClass: null, entryTypeClass: 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType');
        $ref = new UnionType([new ScalarType('string'), new ShapeType([new ShapeField('name', new ScalarType('string'), optional: false)])]);
        $properties = $this->toolWithBody('PUT', [$artefact, $flags], new ShapeType([
            new ShapeField('artefact', new NullableType(new NullableType($ref, optional: false), optional: true), optional: false),
            new ShapeField('flags', new NullableType(new NullableType(new ListType(new ScalarType('bool')), optional: false), optional: true), optional: false),
        ]))['inputSchema']['properties'];
        self::assertSame(['type' => 'string'], $properties['artefact']['anyOf'][0] ?? null);
        self::assertSame(['type' => 'boolean'], $properties['flags']['items'] ?? null);
    }

    public function testAProjectWideAliasIsTheJsonTypeItsTypeScriptIs(): void
    {
        // Through an alias it names in turn.
        $ref = new CollectedFormField(name: 'ref', formTypeClass: 'App\\RefType', required: false, mapped: true, compound: true, dataClass: 'App\\Ref', contract: new ShapeType([
            new ShapeField('id', new NameRefType('Id'), optional: false),
            new ShapeField('count', new NameRefType('Num'), optional: false),
            new ShapeField('on', new NameRefType('Flag'), optional: false),
        ]));
        $endpoint = new CollectedEndpointContract(
            name: 'saveRef',
            domain: 'refs',
            controllerClass: 'App\\RefController',
            methodName: '__invoke',
            responses: [],
            request: new CollectedEndpointRequest(body: new CollectedInputReference(null, 'App\\RefInput', 'RefInput', 'refs', [$ref], new ShapeType([]))),
            mcp: new CollectedMcpTool(name: 'saveRef', description: 'Save a ref.', httpMethod: 'PUT', httpPath: '/refs', effect: McpEffect::Destructive, title: 'A tool', openWorld: true),
        );

        $schema = (new McpManifestBuilder(typeAliases: ['Id' => 'Uuid', 'Uuid' => 'string', 'Num' => 'number', 'Flag' => 'boolean']))->build(['refs' => [$endpoint]])['tools'][0]['inputSchema']['properties']['ref'];
        self::assertSame(['id' => ['type' => 'string'], 'count' => ['type' => 'number'], 'on' => ['type' => 'boolean']], $schema['properties'] ?? null);
    }

    public function testACollectionOfEntriesReadWholeIsAListOfTheShapeItDeclares(): void
    {
        // `items?: list<array{a: int}>`, each entry read whole by its type: objects of that shape —
        // and of an entry class whose shape can't be said here, objects.
        $collection = 'Symfony\\Component\\Form\\Extension\\Core\\Type\\CollectionType';
        $items = new CollectedFormField(name: 'items', formTypeClass: $collection, required: false, mapped: true, compound: true, dataClass: null, entryTypeClass: 'App\\ItemType');
        $refs = new CollectedFormField(name: 'refs', formTypeClass: $collection, required: false, mapped: true, compound: true, dataClass: null, entryTypeClass: 'App\\RefType', entryDataClass: 'App\\RefData', entryCompound: true);

        $properties = $this->toolWithBody('PUT', [$items, $refs], new ShapeType([
            new ShapeField('items', new ListType(new ShapeType([new ShapeField('a', new ScalarType('int'), optional: false)])), optional: true),
            new ShapeField('refs', new ListType(new NameRefType('RefData', 'App\\RefData')), optional: true),
        ]))['inputSchema']['properties'];
        self::assertSame(['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']], 'required' => ['a']]], $properties['items']);
        self::assertSame(['type' => 'array', 'items' => ['type' => 'object']], $properties['refs']);
    }

    public function testACollectionOfScalarEntriesWithADataClassIsAListOfThem(): void
    {
        // A file input, or a custom scalar type with a data class, isn't compound: its entries are
        // what it reads, a value each, not an object.
        $files = new CollectedFormField(name: 'files', formTypeClass: 'Symfony\\Component\\Form\\Extension\\Core\\Type\\CollectionType', required: false, mapped: true, compound: true, dataClass: null, entryTypeClass: 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType', entryDataClass: 'App\\Upload');

        self::assertSame(['type' => 'array', 'items' => ['type' => 'string']], $this->toolWithBody('PUT', [$files], $this->shape('array{files?: list<string>}'))['inputSchema']['properties']['files']);
    }

    public function testAListWhoseBlankIsRefusedTakesAtLeastOneItem(): void
    {
        // `names: []` is submitted as the empty list, which its NotBlank refuses, as `title: ""` is.
        $names = new CollectedFormField(name: 'names', formTypeClass: 'Symfony\\Component\\Form\\Extension\\Core\\Type\\CollectionType', required: false, mapped: true, compound: true, dataClass: null, entryTypeClass: 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType', constraints: [new NotBlank()], blankValue: []);

        self::assertSame(['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1], $this->toolWithBody('PUT', [$names], $this->shape('array{names?: list<string>}'))['inputSchema']['properties']['names']);
    }

    public function testKeysNamedByNumbersAreAnObjectsProperties(): void
    {
        // `array{0: int, 1: string}`: PHP keys its properties 0 and 1, which JSON would write as a list.
        $pair = new CollectedFormField(name: 'pair', formTypeClass: 'App\\PairType', required: false, mapped: true, compound: true, dataClass: 'App\\Pair', contract: new ShapeType([
            new ShapeField('0', new ScalarType('int'), optional: false),
            new ShapeField('1', new ScalarType('string'), optional: false),
        ]));

        $json = json_encode($this->toolWithBody('PUT', [$pair], new ShapeType([]))['inputSchema']['properties']['pair'], \JSON_THROW_ON_ERROR);
        self::assertSame('{"type":"object","properties":{"0":{"type":"integer"},"1":{"type":"string"}},"required":["0","1"]}', $json);
    }

    public function testAFieldLeftOutIsRefusedWhereItsOwnConstraintsSayNotBlankAtTheirTop(): void
    {
        // With `clearMissing` off a POST body's field left out isn't submitted; the processor refuses
        // one whose own `constraints` hold a NotBlank at their top, in any group, and no other.
        $text = 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType';
        $plain = new CollectedFormField(name: 'plain', formTypeClass: $text, required: false, mapped: true, compound: false, dataClass: null, formConstraints: [new NotBlank()], refusedMissing: true);
        $nested = new CollectedFormField(name: 'nested', formTypeClass: $text, required: false, mapped: true, compound: false, dataClass: null, formConstraints: [new Sequentially([new NotBlank(), new Length(max: 5)])]);
        $grouped = new CollectedFormField(name: 'grouped', formTypeClass: $text, required: false, mapped: true, compound: false, dataClass: null, refusedMissing: true);

        self::assertSame(['plain', 'grouped'], $this->toolWithBody('POST', [$plain, $nested, $grouped], $this->shape('array{plain?: string, nested?: string, grouped?: string}'))['inputSchema']['required'] ?? null);
    }

    public function testAnArgumentNamedAsAPathParamIsThePathParam(): void
    {
        // A client puts an argument that names a path param in the path, and nowhere else: what the
        // argument takes is what the segment does. The body's `code`, which may be left out, is never
        // sent — whatever its type, an id or the fields to make one, or another number.
        $text = 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType';
        $code = new CollectedFormField(name: 'mode', formTypeClass: $text, required: false, mapped: true, compound: false, dataClass: null, constraints: [new Length(max: 20)]);
        $schema = $this->pathAndBodyTool([new CollectedPathParam('mode', 'string', '[A-Z]+-[0-9]+', false)], [$code], $this->shape('array{mode?: string}'));
        self::assertSame(['type' => 'string', 'pattern' => '^(?:[A-Z]+-[0-9]+)$'], $schema['properties']['mode']);
        self::assertSame(['mode'], $schema['required']);

        $name = new CollectedFormField(name: 'name', formTypeClass: $text, required: false, mapped: true, compound: false, dataClass: null);
        $either = new CollectedFormField(name: 'mode', formTypeClass: 'App\\PersonType', required: false, mapped: true, compound: true, dataClass: 'App\\Person', children: [$name]);
        $schema = $this->pathAndBodyTool([new CollectedPathParam('mode', 'number', '[0-9]{1,4}', false)], [$either], $this->shape('array{mode?: string|array{name?: string}}'));
        self::assertSame(['type' => 'string', 'pattern' => '^(?:[0-9]{1,4})$'], $schema['properties']['mode']);

        $amount = new CollectedFormField(name: 'mode', formTypeClass: 'Symfony\\Component\\Form\\Extension\\Core\\Type\\NumberType', required: false, mapped: true, compound: false, dataClass: null);
        $schema = $this->pathAndBodyTool([new CollectedPathParam('mode', 'number', '[0-9]+', false)], [$amount], $this->shape('array{mode?: float}'));
        self::assertSame(['type' => 'integer', 'minimum' => 0, 'maximum' => 9007199254740991], $schema['properties']['mode']);
    }

    public function testAQueryFieldTakesTheArgumentOfItsNameFromABodyField(): void
    {
        // A client sends an argument the tool lists as a query parameter in the query string alone:
        // the body's `mode`, which may be left out, is never sent.
        $queryMode = new CollectedFormField(name: 'mode', formTypeClass: 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType', required: false, mapped: true, compound: false, dataClass: null);
        $bodyMode = new CollectedFormField(name: 'mode', formTypeClass: 'Symfony\\Component\\Form\\Extension\\Core\\Type\\IntegerType', required: false, mapped: true, compound: false, dataClass: null);

        $schema = $this->pathAndBodyTool([], [$bodyMode], $this->shape('array{mode?: int}'), [$queryMode], $this->shape('array{mode?: string}'));
        self::assertSame(['type' => 'string'], $schema['properties']['mode']);

        // A path param of the name takes it from both, and the query lists it no longer.
        $tool = $this->pathAndBodyTool([new CollectedPathParam('mode', 'string', '[a-z]+', false)], [$bodyMode], $this->shape('array{mode?: int}'), [$queryMode], $this->shape('array{mode?: string}'), whole: true);
        self::assertSame(['type' => 'string', 'pattern' => '^(?:[a-z]+)$'], $tool['inputSchema']['properties']['mode']);
        self::assertArrayNotHasKey('query', $tool);
    }

    public function testAnIncludeParameterTakesTheArgumentOfItsNameFromABodyField(): void
    {
        // `include` is a query parameter the tool lists: a body field of that name is never sent.
        $include = new CollectedFormField(name: 'include', formTypeClass: 'Symfony\\Component\\Form\\Extension\\Core\\Type\\IntegerType', required: false, mapped: true, compound: false, dataClass: null);
        $contract = new CollectedEndpointContract(
            name: 'saveThing',
            domain: 'things',
            controllerClass: 'App\\ThingController',
            methodName: '__invoke',
            responses: [$this->response(200)],
            request: new CollectedEndpointRequest(body: new CollectedInputReference(null, 'App\\ThingData', 'ThingData', 'things', [$include], $this->shape('array{include?: int}'))),
            mcp: new CollectedMcpTool(name: 'saveThing', description: 'Save a thing.', httpMethod: 'POST', httpPath: '/things', effect: McpEffect::Additive, title: 'A tool', openWorld: true),
        );

        $tool = (new McpManifestBuilder(new IncludeConvention(query: ['include' => 'Opt-in parts.'])))->build(['things' => [$contract]])['tools'][0];
        self::assertSame(['type' => 'string', 'description' => 'Opt-in parts.'], $tool['inputSchema']['properties']['include']);
    }

    public function testAFieldItsContractRequiresButTheServerDoesntIsLeftToTheArgumentAnotherPlaceTakes(): void
    {
        // A PUT's body declares `id: string`, but with `clearMissing` off nothing refuses it left out:
        // a call without it succeeds. The argument fills the path; the field is left out.
        $id = new CollectedFormField(name: 'id', formTypeClass: 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType', required: false, mapped: true, compound: false, dataClass: null, constraints: [new NotBlank()]);
        $endpoint = new CollectedEndpointContract(
            name: 'renameNote',
            domain: 'notes',
            controllerClass: 'App\\NoteController',
            methodName: '__invoke',
            responses: [],
            request: new CollectedEndpointRequest(
                body: new CollectedInputReference(null, 'App\\NoteData', 'NoteData', 'notes', [$id], $this->shape('array{id: string}')),
                pathParams: [new CollectedPathParam('id', 'string')],
            ),
            mcp: new CollectedMcpTool(name: 'renameNote', description: 'Rename a note.', httpMethod: 'PUT', httpPath: '/notes/{id}', effect: McpEffect::Destructive, title: 'A tool', openWorld: true),
        );

        $schema = (new McpManifestBuilder())->build(['notes' => [$endpoint]])['tools'][0]['inputSchema'];
        self::assertSame(['id' => ['type' => 'string']], $schema['properties']);
        self::assertSame(['id'], $schema['required']);
    }

    public function testAPathParamTakesTheArgumentOfAnIncludeParametersName(): void
    {
        // `{expand}` is the path's, so the tool lists no `expand` query parameter.
        $contract = new CollectedEndpointContract(
            name: 'showThing',
            domain: 'things',
            controllerClass: 'App\\ThingController',
            methodName: '__invoke',
            responses: [$this->response(200)],
            request: new CollectedEndpointRequest(pathParams: [new CollectedPathParam('expand', 'string')]),
            mcp: new CollectedMcpTool(name: 'showThing', description: 'Show a thing.', httpMethod: 'GET', httpPath: '/things/{expand}', effect: McpEffect::ReadOnly, title: 'A tool', openWorld: true),
        );

        $tool = (new McpManifestBuilder(new IncludeConvention(query: ['include' => 'Opt-in parts.', 'expand' => 'Records in place.'])))->build(['things' => [$contract]])['tools'][0];
        self::assertSame(['include'], $tool['query']);
        self::assertSame(['type' => 'string'], $tool['inputSchema']['properties']['expand']);
    }

    public function testAFieldThatCantGoWithoutAnArgumentAnotherPlaceTakesFailsNamingBoth(): void
    {
        // The POST's body refuses `id` left out — its own NotBlank — and the argument of its name
        // fills the path: no call the tool makes can succeed.
        $id = new CollectedFormField(name: 'id', formTypeClass: 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType', required: false, mapped: true, compound: false, dataClass: null, constraints: [new NotBlank()], formConstraints: [new NotBlank()], refusedMissing: true);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('The MCP tool saveThing takes the body field "id", which it can never send: the argument of that name fills the path param {id}. Rename one of them, or take the field out of the body.');

        $this->pathAndBodyTool([new CollectedPathParam('id', 'string')], [$id], $this->shape('array{id: string}'));
    }

    public function testAFieldLeftOutOfAnyWriteIsSubmittedBlankWithClearMissing(): void
    {
        // `$form->submit($data)` — the bundled RequestFormProcessor's — submits with `clearMissing`
        // on whatever the method, PATCH too: a PATCH or a PUT without `name` submits it blank,
        // which its NotBlank refuses. Without it a field left out isn't submitted: a POST alone
        // makes its object anew, whose `name` is null, which its property's NotBlank refuses.
        $name = new CollectedFormField(name: 'name', formTypeClass: 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType', required: false, mapped: true, compound: false, dataClass: null, constraints: [new NotBlank()], heldConstraints: [new NotBlank()]);
        $required = static function (string $method, bool $clearMissing) use ($name): ?array {
            $endpoint = new CollectedEndpointContract(
                name: 'saveProduct',
                domain: 'products',
                controllerClass: 'App\\ProductController',
                methodName: '__invoke',
                responses: [],
                request: new CollectedEndpointRequest(body: new CollectedInputReference(null, 'App\\ProductData', 'ProductData', 'products', [$name], new ShapeType([new ShapeField('name', new ScalarType('string'), optional: true)]))),
                mcp: new CollectedMcpTool(name: 'saveProduct', description: 'Save a product.', httpMethod: $method, httpPath: '/products', effect: 'GET' === $method ? McpEffect::ReadOnly : McpEffect::Additive, title: 'A tool', openWorld: true),
            );

            return (new McpManifestBuilder(clearMissing: $clearMissing))->build(['products' => [$endpoint]])['tools'][0]['inputSchema']['required'] ?? null;
        };

        self::assertSame(['name'], $required('PUT', true));
        self::assertSame(['name'], $required('PATCH', true));
        self::assertNull($required('PUT', false));
        self::assertNull($required('PATCH', false));
        self::assertSame(['name'], $required('POST', false));
    }

    public function testAQueryFieldLeftOutIsSubmittedBlankWithClearMissing(): void
    {
        // A query form is submitted as a body is: with `clearMissing` on, a filter left out is
        // submitted blank, which its NotBlank refuses, whatever the method.
        $status = new CollectedFormField(name: 'status', formTypeClass: 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType', required: false, mapped: true, compound: false, dataClass: null, constraints: [new NotBlank()]);
        $required = static function (bool $clearMissing) use ($status): ?array {
            $endpoint = new CollectedEndpointContract(
                name: 'listProducts',
                domain: 'products',
                controllerClass: 'App\\ProductController',
                methodName: '__invoke',
                responses: [],
                request: new CollectedEndpointRequest(query: new CollectedInputReference(null, 'App\\ProductFilter', 'ProductFilter', 'products', [$status], new ShapeType([new ShapeField('status', new ScalarType('string'), optional: true)]))),
                mcp: new CollectedMcpTool(name: 'listProducts', description: 'List products.', httpMethod: 'GET', httpPath: '/products', effect: McpEffect::ReadOnly, title: 'A tool', openWorld: true),
            );

            return (new McpManifestBuilder(clearMissing: $clearMissing))->build(['products' => [$endpoint]])['tools'][0]['inputSchema']['required'] ?? null;
        };

        self::assertSame(['status'], $required(true));
        self::assertNull($required(false));
    }

    public function testAProjectWideAliasIsAScalarTheContractDeclares(): void
    {
        // `owner: UuidStr|array{name: string}` takes the id as `string|array{…}` does; a checkbox's
        // `on: Flag`, Flag a boolean, is a boolean whatever its form type's name guesses.
        $owner = new CollectedFormField(name: 'owner', formTypeClass: 'App\\OwnerType', required: false, mapped: true, compound: true, dataClass: 'App\\Owner', children: [$this->scalarField('name', 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType', required: true)]);
        $on = new CollectedFormField(name: 'on', formTypeClass: 'App\\ToggleType', required: false, mapped: true, compound: false, dataClass: null);
        $endpoint = new CollectedEndpointContract(
            name: 'saveThing',
            domain: 'things',
            controllerClass: 'App\\ThingController',
            methodName: '__invoke',
            responses: [],
            request: new CollectedEndpointRequest(body: new CollectedInputReference(null, 'App\\ThingData', 'ThingData', 'things', [$owner, $on], new ShapeType([
                new ShapeField('owner', new UnionType([new NameRefType('UuidStr'), new ShapeType([new ShapeField('name', new ScalarType('string'), optional: false)])]), optional: true),
                new ShapeField('on', new NameRefType('Flag'), optional: true),
            ]))),
            mcp: new CollectedMcpTool(name: 'saveThing', description: 'Save a thing.', httpMethod: 'PUT', httpPath: '/things', effect: McpEffect::Destructive, title: 'A tool', openWorld: true),
        );

        $properties = (new McpManifestBuilder(typeAliases: ['UuidStr' => 'string', 'Flag' => 'boolean']))->build(['things' => [$endpoint]])['tools'][0]['inputSchema']['properties'];
        self::assertSame(['type' => 'string'], $properties['owner']['anyOf'][0] ?? null);
        self::assertSame(['type' => 'boolean'], $properties['on']);
    }

    public function testAnIntersectionWhoseBaseCantBeReadStillSaysItsOwnKeys(): void
    {
        // `address?: Base & array{line2?: string}`, Base not readable here: its own keys still say
        // `line2` may be left out, as the top level reads them.
        $address = new CollectedFormField(name: 'address', formTypeClass: 'App\\AddressType', required: false, mapped: true, compound: true, dataClass: 'App\\Address', children: [$this->scalarField('line2', 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType', required: true)]);
        $contract = new ShapeType([new ShapeField('address', new IntersectionType(new NameRefType('Base'), new ShapeType([new ShapeField('line2', new ScalarType('string'), optional: true)])), optional: true)]);

        self::assertArrayNotHasKey('required', $this->toolWithBody('PUT', [$address], $contract)['inputSchema']['properties']['address']);
    }

    public function testAMultipleChoiceWithChoicesLoadedLaterIsAList(): void
    {
        // An EntityType's choices come from a loader: none are known here, but the field still takes
        // a list of the values it reads, as strings.
        $tags = new CollectedFormField(name: 'tags', formTypeClass: 'Symfony\\Bridge\\Doctrine\\Form\\Type\\EntityType', required: false, mapped: true, compound: false, dataClass: null, multiple: true);

        self::assertSame(['type' => 'array', 'items' => ['type' => 'string']], $this->toolWithBody('PUT', [$tags], $this->shape('array{tags?: list<string>}'))['inputSchema']['properties']['tags']);
    }

    public function testAnEscapedBackslashIsNoControlEscape(): void
    {
        // `\\\\n` is a backslash, then `n`: no padding a trimmed value could carry.
        $text = 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType';
        $path = new CollectedFormField(name: 'path', formTypeClass: $text, required: false, mapped: true, compound: false, dataClass: null, constraints: [new NotBlank(), new Regex('/^\\\\n[A-Z]$/D')]);

        $properties = $this->toolWithBody('POST', [$path], $this->shape('array{path?: string}'))['inputSchema']['properties'];
        self::assertSame(['type' => 'string', 'pattern' => '^(?:\\\\n[A-Z])$'], $properties['path']);
    }

    public function testAWordBoundaryCannotMatchPaddingAClassBackspaceCan(): void
    {
        // Outside a class `\\b` is a word boundary, which no padding matches: a trimmed field keeps
        // its pattern. Inside one it is a backspace, which a padded value could carry.
        $text = 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType';
        $word = new CollectedFormField(name: 'word', formTypeClass: $text, required: false, mapped: true, compound: false, dataClass: null, constraints: [new NotBlank(), new Regex('/^\\bfoo\\b$/D')]);
        $class = new CollectedFormField(name: 'class', formTypeClass: $text, required: false, mapped: true, compound: false, dataClass: null, constraints: [new NotBlank(), new Regex('/^[a\\b]+$/D')]);
        $after = new CollectedFormField(name: 'after', formTypeClass: $text, required: false, mapped: true, compound: false, dataClass: null, constraints: [new NotBlank(), new Regex('/^[A-Z]+\\b$/D')]);

        $properties = $this->toolWithBody('POST', [$word, $class, $after], $this->shape('array{word?: string, class?: string, after?: string}'))['inputSchema']['properties'];
        self::assertSame(['type' => 'string', 'pattern' => '^(?:\\bfoo\\b)$'], $properties['word']);
        self::assertSame(['type' => 'string', 'minLength' => 1], $properties['class']);
        self::assertSame(['type' => 'string', 'pattern' => '^(?:[A-Z]+\\b)$'], $properties['after'], 'A boundary after a class closes');
    }

    public function testAConstraintNestedInAnotherGroupBoundsNothing(): void
    {
        // The sequence is in both groups, its Regex and Length in Strict alone: validated by
        // default, 'abcdef' is taken, so no client may be told to refuse it.
        $text = 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType';
        $sequence = new Sequentially([new Regex('/^\\d+$/', groups: ['Strict']), new Length(max: 3, groups: ['Strict'])], groups: ['Default', 'Strict']);
        self::assertCount(0, Validation::createValidator()->validate('abcdef', [$sequence]));
        $code = new CollectedFormField(name: 'code', formTypeClass: $text, required: false, mapped: true, compound: false, dataClass: null, constraints: [$sequence]);

        $tool = $this->toolWithBody('POST', [$code], $this->shape('array{code?: string}'));
        self::assertSame(['type' => 'string'], $tool['inputSchema']['properties']['code']);
    }

    public function testAPathParamIsTheJsonTypeItsTypeIs(): void
    {
        // A number, a boolean, or what a path segment is: a string, whatever narrower type it has.
        $properties = $this->pathTool([
            new CollectedPathParam('id', 'number'),
            new CollectedPathParam('flag', 'boolean'),
            new CollectedPathParam('kind', "'a' | 'b'"),
            new CollectedPathParam('ref', 'Ref', standsFor: 'number'),
        ]);

        self::assertSame(['type' => 'number'], $properties['id']);
        self::assertSame(['type' => 'boolean'], $properties['flag']);
        self::assertSame(['type' => 'string'], $properties['kind']);
        self::assertSame(['type' => 'number'], $properties['ref']);
    }

    public function testAnEntrysBlankItsTransformerFailsIsRefusedToo(): void
    {
        $collection = 'Symfony\\Component\\Form\\Extension\\Core\\Type\\CollectionType';
        $text = 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType';
        $serials = new CollectedFormField(name: 'serials', formTypeClass: $collection, required: false, mapped: true, compound: true, dataClass: null, entryTypeClass: $text, entryBlankValue: new FailedBlank());

        $body = $this->toolWithBody('PUT', [$serials], $this->shape('array{serials?: list<string|null>}'))['inputSchema']['properties'];
        self::assertSame(['type' => 'string', 'minLength' => 1], $body['serials']['items']);
    }

    public function testABlankItsTransformerFailsIsRefused(): void
    {
        // Submitted blank, the serial's transformer fails: the form is invalid, a 422. So a POST
        // requires it, and no update may send it null — whatever its contract says.
        $fields = array_column((new FormTypeInspector())->inspect(BlankNoteType::class, blanks: true)['fields'], null, 'name');
        $contract = $this->shape('array{serial?: string|null}');

        self::assertSame(['serial'], $this->toolWithBody('POST', [$fields['serial']], $contract, clearMissing: true)['inputSchema']['required'] ?? []);
        self::assertSame(['type' => 'string', 'minLength' => 1], $this->toolWithBody('PUT', [$fields['serial']], $contract)['inputSchema']['properties']['serial']);
    }

    public function testAKeyAnIntersectionRequiresOnEitherSideIsRequired(): void
    {
        // `Base & array{product?: string}` where Base says `product: string`: both hold, so the key
        // can't be left out — as the Endpoint's `query:` says.
        $product = $this->scalarField('product', 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType', required: false);
        $endpoint = new CollectedEndpointContract(
            name: 'listTasks',
            domain: 'tasks',
            controllerClass: 'App\\ListController',
            methodName: '__invoke',
            responses: [],
            request: new CollectedEndpointRequest(
                query: new CollectedInputReference(null, 'App\\TaskFilterData', 'TaskFilterData', 'tasks', [$product], $this->shape('array{product?: string}'), $this->shape('array{product: string}')),
            ),
            mcp: new CollectedMcpTool(name: 'listTasks', description: 'The tasks.', httpMethod: 'GET', httpPath: '/tasks', effect: McpEffect::ReadOnly, title: 'A tool', openWorld: true),
        );

        self::assertSame(['product'], (new McpManifestBuilder())->build(['tasks' => [$endpoint]])['tools'][0]['inputSchema']['required'] ?? []);
    }

    public function testAKeyAnIntersectionLetsTakeNullOnOneSideOnlyTakesNone(): void
    {
        // `Base & array{description?: string|null}` where Base says `description?: string`: the
        // intersection admits no null, as the TypeScript's `Base & {…}` doesn't.
        $text = 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType';
        $description = $this->scalarField('description', $text, required: false);
        $endpoint = new CollectedEndpointContract(
            name: 'saveTask',
            domain: 'tasks',
            controllerClass: 'App\\TaskController',
            methodName: '__invoke',
            responses: [],
            request: new CollectedEndpointRequest(
                body: new CollectedInputReference(null, 'App\\TaskData', 'TaskData', 'tasks', [$description], $this->shape('array{description?: string|null}'), $this->shape('array{description?: string}')),
            ),
            mcp: new CollectedMcpTool(name: 'saveTask', description: 'Save a task.', httpMethod: 'PUT', httpPath: '/tasks', effect: McpEffect::Destructive, title: 'A tool', openWorld: true),
        );

        $schema = (new McpManifestBuilder())->build(['tasks' => [$endpoint]])['tools'][0]['inputSchema'];
        self::assertSame(['type' => 'string'], $schema['properties']['description']);
        self::assertArrayNotHasKey('required', $schema);
    }

    public function testANestedKeyIsRequiredAsItsContractSays(): void
    {
        // An embedded form never sets `required`, which defaults to true; the contract says `line2`
        // may be left out — inside an object as at the top. A POST still requires what its form
        // refuses blank, nested or not.
        $text = 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType';
        $address = new CollectedFormField(
            name: 'address',
            formTypeClass: 'App\\AddressType',
            required: true,
            mapped: true,
            compound: true,
            dataClass: 'App\\AddressData',
            children: [
                $this->scalarField('line1', $text, required: true),
                $this->scalarField('line2', $text, required: true),
                new CollectedFormField(name: 'postcode', formTypeClass: $text, required: true, mapped: true, compound: false, dataClass: null, constraints: [new NotBlank()]),
            ],
        );
        $contract = $this->shape('array{address: array{line1: string, line2?: string, postcode?: string}}');

        self::assertSame(['line1'], $this->toolWithBody('PUT', [$address], $contract)['inputSchema']['properties']['address']['required']);
        self::assertSame(['line1', 'postcode'], $this->toolWithBody('POST', [$address], $contract, clearMissing: true)['inputSchema']['properties']['address']['required']);
    }

    public function testAKeyTypedMixedMayBeLeftOutOfAQuery(): void
    {
        // `mixed` admits null, as its TypeScript `unknown` does: AsQuery<T> makes it optional.
        $filter = $this->scalarField('filter', 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType', required: true);

        self::assertArrayNotHasKey('required', $this->toolTaking([$filter], $this->shape('array{filter: mixed}'))['inputSchema']);
    }

    public function testAQueryKeyThatMayBeNullMayBeLeftOut(): void
    {
        // A query string carries no null: `product: string|null` is sent by leaving it out.
        $product = $this->scalarField('product', 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType', required: true);
        $contract = (new PhpDocShapeParser())->parse('array{product: string|null}');
        self::assertInstanceOf(ShapeType::class, $contract);

        $schema = $this->toolTaking([$product], $contract)['inputSchema'];
        self::assertArrayNotHasKey('required', $schema);
        self::assertSame(['type' => 'string'], $schema['properties']['product']);
    }

    public function testACollectionEntryItsConstraintsHoldToANonNullValueTakesNoNull(): void
    {
        $text = 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType';
        $tags = new CollectedFormField(name: 'tags', formTypeClass: 'Symfony\\Component\\Form\\Extension\\Core\\Type\\CollectionType', required: false, mapped: true, compound: true, dataClass: null, entryTypeClass: $text, entryConstraints: [new NotNull()]);
        $labels = new CollectedFormField(name: 'labels', formTypeClass: 'Symfony\\Component\\Form\\Extension\\Core\\Type\\CollectionType', required: false, mapped: true, compound: true, dataClass: null, entryTypeClass: $text);
        $contract = (new PhpDocShapeParser())->parse('array{tags?: list<string|null>, labels?: list<string|null>}');
        self::assertInstanceOf(ShapeType::class, $contract);

        $body = $this->toolWithBody('PUT', [$tags, $labels], $contract)['inputSchema']['properties'];
        self::assertSame(['type' => 'string', 'minLength' => 1], $body['tags']['items']);
        self::assertSame(['type' => ['string', 'null']], $body['labels']['items']);
    }

    public function testACollectionEntryKeptAnEmptyStringTakesNoNullWhereANotBlankRefusesIt(): void
    {
        // Its entry_options give each entry empty_data '': a null sent for one reaches validation
        // as '', which NotBlank(allowNull: true) refuses and a NotNull lets through. And `""` sent
        // for one is that blank too: a code takes at least one character.
        $text = 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType';
        $collection = 'Symfony\\Component\\Form\\Extension\\Core\\Type\\CollectionType';
        $codes = new CollectedFormField(name: 'codes', formTypeClass: $collection, required: false, mapped: true, compound: true, dataClass: null, entryTypeClass: $text, entryConstraints: [new NotBlank(allowNull: true)], entryBlankValue: '');
        $notes = new CollectedFormField(name: 'notes', formTypeClass: $collection, required: false, mapped: true, compound: true, dataClass: null, entryTypeClass: $text, entryConstraints: [new NotNull()], entryBlankValue: '');
        $contract = (new PhpDocShapeParser())->parse('array{codes?: list<string|null>, notes?: list<string|null>}');
        self::assertInstanceOf(ShapeType::class, $contract);

        $body = $this->toolWithBody('PUT', [$codes, $notes], $contract)['inputSchema']['properties'];
        self::assertSame(['type' => 'string', 'minLength' => 1], $body['codes']['items']);
        self::assertSame(['type' => ['string', 'null']], $body['notes']['items']);
    }

    public function testARegexOnAValueTheFormTransformsIsNoPattern(): void
    {
        // It validates what the transformer makes of the value — `so-12` uppercased, say — not what
        // a caller sends, so as a pattern it would refuse what the server takes.
        $field = new CollectedFormField(name: 'code', formTypeClass: 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType', required: false, mapped: true, compound: false, dataClass: null, constraints: [new Regex('/^[A-Z]+-[0-9]+$/')], transformsValue: true);

        self::assertSame(['type' => 'string'], $this->toolWithBody('PUT', [$field], new ShapeType([]))['inputSchema']['properties']['code']);
    }

    public function testAFieldRebuiltWithItsDeclaredContractsKeepsItsTrim(): void
    {
        $field = new CollectedFormField(name: 'code', formTypeClass: 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType', required: false, mapped: true, compound: false, dataClass: null, trim: false);

        self::assertFalse($field->withDeclared([], [], null)->trim);
    }

    public function testAKeyInsideAnEmbeddedFormOrACollectionEntryTakesNullWhereItsContractSaysSo(): void
    {
        // The form says what an embedded form's and an entry's fields are; the contract still says
        // which of them an update may clear.
        $text = 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType';
        $address = new CollectedFormField(
            name: 'address',
            formTypeClass: 'App\\AddressType',
            required: false,
            mapped: true,
            compound: true,
            dataClass: 'App\\AddressData',
            children: [$this->scalarField('line1', $text, required: true), $this->scalarField('line2', $text, required: false)],
        );
        $notes = $this->collectionField('notes', 'App\\NoteType', required: false, entryChildren: [$this->scalarField('note', $text, required: false)]);
        $tags = $this->collectionField('tags', $text, required: false);
        $contract = (new PhpDocShapeParser())->parse('array{address?: array{line1: string, line2: string|null}, notes?: list<array{note: string|null}>, tags?: list<string|null>}');
        self::assertInstanceOf(ShapeType::class, $contract);

        $body = $this->toolWithBody('PUT', [$address, $notes, $tags], $contract)['inputSchema']['properties'];

        self::assertSame(['type' => 'string'], $body['address']['properties']['line1']);
        self::assertSame(['type' => ['string', 'null']], $body['address']['properties']['line2']);
        self::assertSame(['type' => ['string', 'null']], $body['notes']['items']['properties']['note']);
        self::assertSame(['type' => ['string', 'null']], $body['tags']['items']);

        $query = $this->toolTaking([$address, $notes, $tags], $contract)['inputSchema']['properties'];
        self::assertSame(['type' => 'string'], $query['address']['properties']['line2']);
        self::assertSame(['type' => 'string'], $query['notes']['items']['properties']['note']);
        self::assertSame(['type' => 'string'], $query['tags']['items']);
    }

    public function testAnEmbeddedFormTakesNoNullWhateverItsContractSays(): void
    {
        // Symfony submits a compound form's children, never the form as a whole: a null sent for it
        // is an empty array, so its fields are cleared one by one — a 422 from a NotBlank, or a
        // record of nulls — and never the null an update's "clear this" means. A list's null is an
        // empty list, which is a clear.
        $text = 'Symfony\\Component\\Form\\Extension\\Core\\Type\\TextType';
        $address = new CollectedFormField(
            name: 'address',
            formTypeClass: 'App\\AddressType',
            required: false,
            mapped: true,
            compound: true,
            dataClass: 'App\\AddressData',
            children: [$this->scalarField('street', $text, required: true)],
        );
        $billing = new CollectedFormField(
            name: 'billing',
            formTypeClass: 'App\\BillingType',
            required: false,
            mapped: true,
            compound: true,
            dataClass: 'App\\BillingData',
            children: [$address],
        );
        $tags = $this->collectionField('tags', $text, required: false);
        $contract = (new PhpDocShapeParser())->parse('array{address?: array{street: string}|null, billing?: array{address: array{street: string}|null}, tags?: list<string>|null}');
        self::assertInstanceOf(ShapeType::class, $contract);

        $body = $this->toolWithBody('PUT', [$address, $billing, $tags], $contract)['inputSchema']['properties'];

        self::assertSame('object', $body['address']['type']);
        self::assertSame('object', $body['billing']['properties']['address']['type']);
        self::assertSame(['array', 'null'], $body['tags']['type']);
    }

    public function testAKeyThatMayBeNullInsideAQueryShapeMayBeLeftOut(): void
    {
        // A query string carries no null, nested or not: `from: string|null` is sent by leaving it out.
        $range = new CollectedFormField(
            name: 'range',
            formTypeClass: 'App\\RangeType',
            required: false,
            mapped: true,
            compound: true,
            dataClass: 'App\\RangeData',
            contract: $this->shape('array{from: string|null, to?: string, until: string}'),
        );
        $contract = $this->shape('array{range?: array{from: string|null, to?: string, until: string}}');

        $query = $this->toolTaking([$range], $contract)['inputSchema']['properties']['range'];
        self::assertSame(['until'], $query['required']);
        self::assertSame(['type' => 'string'], $query['properties']['from']);

        $body = $this->toolWithBody('PUT', [$range], $contract)['inputSchema']['properties']['range'];
        self::assertSame(['from', 'until'], $body['required']);
        self::assertSame(['type' => ['string', 'null']], $body['properties']['from']);
    }

    private function shape(string $type): ShapeType
    {
        $shape = (new PhpDocShapeParser())->parse($type);
        self::assertInstanceOf(ShapeType::class, $shape);

        return $shape;
    }

    /**
     * @param list<CollectedPathParam> $params
     *
     * @return array<string, mixed> the tool's input properties
     */
    private function pathTool(array $params): array
    {
        $endpoint = new CollectedEndpointContract(
            name: 'showThing',
            domain: 'things',
            controllerClass: 'App\\ThingController',
            methodName: '__invoke',
            responses: [],
            request: new CollectedEndpointRequest(pathParams: $params),
            mcp: new CollectedMcpTool(name: 'showThing', description: 'A thing.', httpMethod: 'GET', httpPath: '/things/' . implode('/', array_map(static fn (CollectedPathParam $param): string => '{' . $param->name . '}', $params)), effect: McpEffect::ReadOnly, title: 'A tool', openWorld: true),
        );

        return (new McpManifestBuilder())->build(['things' => [$endpoint]])['tools'][0]['inputSchema']['properties'];
    }

    public function testACollectedFilterFormPublishesWhatItsDataClassDeclares(): void
    {
        // End to end over the fixture project: ProjectFiltersData declares three optional keys, one
        // of them a bool bound by a CheckboxType.
        $srcDir = __DIR__ . '/../Fixture/Fixtures';
        $contracts = (new EndpointContractCollector())->collect($srcDir, (new ResponseClassCollector())->collectIndex($srcDir));

        $list = null;
        foreach ($contracts['Projects'] as $contract) {
            if ('listProjectsAction' === $contract->methodName) {
                $list = $contract;
            }
        }
        self::assertNotNull($list);

        $query = $list->request?->query;
        self::assertNotNull($query);
        self::assertNotNull($query->contract);
        self::assertSame(['search', 'page', 'archived'], array_map(static fn (ShapeField $key): string => $key->name, $query->contract->fields));

        $tool = $this->toolTaking($query->fields, $query->contract);
        self::assertSame([
            'search' => ['type' => 'string'],
            'page' => ['type' => 'integer'],
            'archived' => ['type' => 'boolean'],
        ], $tool['inputSchema']['properties']);
        self::assertArrayNotHasKey('required', $tool['inputSchema']);
    }

    /**
     * The tool a list endpoint becomes when its query form has these fields and its data class
     * declares this contract.
     *
     * @param list<CollectedFormField> $fields
     *
     * @return array<string, mixed>
     */
    private function toolTaking(array $fields, ?ShapeType $contract): array
    {
        $endpoint = new CollectedEndpointContract(
            name: 'listTasks',
            domain: 'tasks',
            controllerClass: 'App\\ListController',
            methodName: '__invoke',
            responses: [],
            request: new CollectedEndpointRequest(
                query: new CollectedInputReference(null, 'App\\TaskFilterData', 'TaskFilterData', 'tasks', $fields, $contract),
            ),
            mcp: new CollectedMcpTool(name: 'listTasks', description: 'The tasks.', httpMethod: 'GET', httpPath: '/tasks', effect: McpEffect::ReadOnly, title: 'A tool', openWorld: true),
        );

        return (new McpManifestBuilder())->build(['tasks' => [$endpoint]])['tools'][0];
    }

    /**
     * The tool an endpoint becomes when its body form has these fields and its data class declares
     * this contract — submitted with `clearMissing` on, so what a field left out is turns on what its
     * form makes of a blank, or off.
     *
     * @param list<CollectedFormField> $fields
     * @param array<string, string>    $typeAliases
     *
     * @return array<string, mixed>
     */
    private function toolWithBody(string $httpMethod, array $fields, ShapeType $contract, bool $clearMissing = false, array $typeAliases = []): array
    {
        $endpoint = new CollectedEndpointContract(
            name: 'saveProject',
            domain: 'projects',
            controllerClass: 'App\\ProjectController',
            methodName: '__invoke',
            responses: [],
            request: new CollectedEndpointRequest(
                body: new CollectedInputReference(null, 'App\\ProjectData', 'ProjectData', 'projects', $fields, $contract),
            ),
            mcp: new CollectedMcpTool(name: 'saveProject', description: 'Save a project.', httpMethod: $httpMethod, httpPath: '/projects', effect: 'GET' === $httpMethod ? McpEffect::ReadOnly : McpEffect::Destructive, title: 'A tool', openWorld: true),
        );

        return (new McpManifestBuilder(clearMissing: $clearMissing, typeAliases: $typeAliases))->build(['projects' => [$endpoint]])['tools'][0];
    }

    /**
     * The input schema of a POST tool whose path takes these params, whose body these fields, and
     * whose query those — or, `$whole`, the tool.
     *
     * @param list<CollectedPathParam> $pathParams
     * @param list<CollectedFormField> $bodyFields
     * @param list<CollectedFormField> $queryFields
     *
     * @return array<string, mixed>
     */
    private function pathAndBodyTool(array $pathParams, array $bodyFields, ShapeType $bodyContract, array $queryFields = [], ?ShapeType $queryContract = null, bool $whole = false): array
    {
        $endpoint = new CollectedEndpointContract(
            name: 'saveThing',
            domain: 'things',
            controllerClass: 'App\\ThingController',
            methodName: '__invoke',
            responses: [],
            request: new CollectedEndpointRequest(
                query: [] === $queryFields ? null : new CollectedInputReference(null, 'App\\ThingQuery', 'ThingQuery', 'things', $queryFields, $queryContract),
                body: new CollectedInputReference(null, 'App\\ThingData', 'ThingData', 'things', $bodyFields, $bodyContract),
                pathParams: [] === $pathParams ? null : $pathParams,
            ),
            mcp: new CollectedMcpTool(name: 'saveThing', description: 'Save a thing.', httpMethod: 'POST', httpPath: '/things/' . implode('/', array_map(static fn (CollectedPathParam $param): string => '{' . $param->name . '}', $pathParams)), effect: McpEffect::Additive, title: 'A tool', openWorld: true),
        );

        $tool = (new McpManifestBuilder())->build(['things' => [$endpoint]])['tools'][0];

        return $whole ? $tool : $tool['inputSchema'];
    }

    private function response(int $status): CollectedApiResponseClass
    {
        return new CollectedApiResponseClass('App\\Response' . $status, 'Response' . $status, 'misc', '', $status, false, []);
    }
}
