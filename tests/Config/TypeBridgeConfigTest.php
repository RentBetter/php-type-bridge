<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Tests\Config;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PTGS\TypeBridge\Config\McpHeaderArgument;
use PTGS\TypeBridge\Config\TypeBridgeConfig;
use PTGS\TypeBridge\Tests\Fixture\HeaderMcpFixtures\Common\Entity\Account;
use PTGS\TypeBridge\Tests\Fixture\HeaderMcpFixtures\Common\Entity\TeamAccount;
use RuntimeException;

final class TypeBridgeConfigTest extends TestCase
{
    public function test_defaults_when_array_is_empty(): void
    {
        $config = TypeBridgeConfig::fromArray([]);

        self::assertSame('', $config->typescript->interfacePrefix);
        self::assertSame([], $config->preserveNull);
    }

    public function test_parses_typescript_and_preserve_null_sections(): void
    {
        $config = TypeBridgeConfig::fromArray([
            'typescript' => [
                'interfacePrefix' => 'I',
            ],
            'preserveNull' => [
                'IProject.archivedAt',
                'IProjectStage.parentId',
            ],
        ]);

        self::assertSame('I', $config->typescript->interfacePrefix);
        self::assertSame(['IProject.archivedAt', 'IProjectStage.parentId'], $config->preserveNull);
        self::assertTrue($config->isPreserveNull('IProject', 'archivedAt'));
        self::assertFalse($config->isPreserveNull('IProject', 'unrelated'));
    }

    public function test_parses_output_structure_section(): void
    {
        $config = TypeBridgeConfig::fromArray([
            'output' => [
                'segmentCase' => 'perSegmentLcFirst',
                'importStrategy' => 'alias',
                'aliasBase' => '@/api/genTypes',
            ],
        ]);

        self::assertSame(\PTGS\TypeBridge\Config\SegmentCase::PerSegmentLcFirst, $config->output->segmentCase);
        self::assertSame('@/api/genTypes', $config->output->aliasBase);
    }

    public function test_rejects_unknown_top_level_keys(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unknown TypeBridge config keys: bogus');

        TypeBridgeConfig::fromArray(['bogus' => []]);
    }

    public function test_rejects_non_list_preserve_null(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('preserveNull');

        TypeBridgeConfig::fromArray(['preserveNull' => ['key' => 'value']]);
    }

    public function test_rejects_preserve_null_entries_without_dot_separator(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ShapeName.fieldName');

        TypeBridgeConfig::fromArray(['preserveNull' => ['no_dot']]);
    }

    public function test_rejects_non_string_preserve_null_entries(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('preserveNull');

        TypeBridgeConfig::fromArray(['preserveNull' => [123]]);
    }

    public function test_parses_mcp_scope_attribute(): void
    {
        self::assertNull(TypeBridgeConfig::fromArray([])->mcpScopeAttribute);

        $config = TypeBridgeConfig::fromArray(['mcpScopeAttribute' => 'App\\Security\\TokenAccess']);

        self::assertSame('App\\Security\\TokenAccess', $config->mcpScopeAttribute);
    }

    public function test_rejects_non_string_mcp_scope_attribute(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('mcpScopeAttribute');

        TypeBridgeConfig::fromArray(['mcpScopeAttribute' => '']);
    }

    public function test_parses_mcp_scope_property(): void
    {
        self::assertNull(TypeBridgeConfig::fromArray([])->mcpScopeProperty);

        $config = TypeBridgeConfig::fromArray([
            'mcpScopeAttribute' => 'App\\Security\\Authorize',
            'mcpScopeProperty' => 'scope',
        ]);

        self::assertSame('scope', $config->mcpScopeProperty);
    }

    public function test_rejects_non_string_mcp_scope_property(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('mcpScopeProperty');

        TypeBridgeConfig::fromArray([
            'mcpScopeAttribute' => 'App\\Security\\Authorize',
            'mcpScopeProperty' => '',
        ]);
    }

    public function test_rejects_mcp_scope_property_without_an_attribute(): void
    {
        // Naming a property on an attribute that was never configured is a config mistake, not
        // a no-op — silently ignoring it would leave scopes uncollected.
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('which is not set');

        TypeBridgeConfig::fromArray(['mcpScopeProperty' => 'scope']);
    }

    public function test_parses_mcp_description_attribute_and_property(): void
    {
        $config = TypeBridgeConfig::fromArray([]);
        self::assertNull($config->mcpDescriptionAttribute);
        self::assertNull($config->mcpDescriptionProperty);

        $config = TypeBridgeConfig::fromArray([
            'mcpDescriptionAttribute' => 'App\\Spec\\Api',
            'mcpDescriptionProperty' => 'summary',
        ]);

        self::assertSame('App\\Spec\\Api', $config->mcpDescriptionAttribute);
        self::assertSame('summary', $config->mcpDescriptionProperty);
    }

    public function test_rejects_non_string_mcp_description_attribute(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('mcpDescriptionAttribute');

        TypeBridgeConfig::fromArray(['mcpDescriptionAttribute' => '']);
    }

    public function test_rejects_mcp_description_property_without_an_attribute(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('"mcpDescriptionAttribute", which is not set');

        TypeBridgeConfig::fromArray(['mcpDescriptionProperty' => 'summary']);
    }

    public function test_parses_mcp_param_description_attribute_and_property(): void
    {
        $config = TypeBridgeConfig::fromArray([]);
        self::assertNull($config->mcpParamDescriptionAttribute);
        self::assertNull($config->mcpParamDescriptions());

        $config = TypeBridgeConfig::fromArray([
            'mcpParamDescriptionAttribute' => 'App\\Spec\\Param',
            'mcpParamDescriptionProperty' => 'summary',
        ]);

        self::assertSame('App\\Spec\\Param', $config->mcpParamDescriptionAttribute);
        self::assertSame('summary', $config->mcpParamDescriptionProperty);
        self::assertSame('App\\Spec\\Param', $config->mcpParamDescriptions()?->attribute);
        self::assertSame('summary', $config->mcpParamDescriptions()->property);
    }

    public function test_rejects_mcp_param_description_property_without_an_attribute(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('"mcpParamDescriptionAttribute", which is not set');

        TypeBridgeConfig::fromArray(['mcpParamDescriptionProperty' => 'summary']);
    }

    public function test_from_file_loads_php_array(): void
    {
        $path = sys_get_temp_dir() . '/type-bridge-config-' . bin2hex(random_bytes(6)) . '.php';
        file_put_contents($path, <<<'PHP'
<?php

return [
    'typescript' => ['interfacePrefix' => 'I'],
    'preserveNull' => ['IFoo.bar'],
];
PHP);

        try {
            $config = TypeBridgeConfig::fromFile($path);
            self::assertSame('I', $config->typescript->interfacePrefix);
            self::assertSame(['IFoo.bar'], $config->preserveNull);
        } finally {
            unlink($path);
        }
    }

    public function test_from_file_errors_when_path_missing(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('was not found');

        TypeBridgeConfig::fromFile('/nonexistent/path/config.php');
    }

    public function test_from_file_records_the_project_directory_the_routing_resolves_against(): void
    {
        $dir = sys_get_temp_dir() . '/type-bridge-config-' . bin2hex(random_bytes(6));
        mkdir($dir);
        $path = $dir . '/type-bridge.php';
        file_put_contents($path, "<?php\n\nreturn ['routing' => 'config/routes.yaml'];\n");

        try {
            $config = TypeBridgeConfig::fromFile($path);
            self::assertSame('config/routes.yaml', $config->routing);
            self::assertSame(realpath($dir), $config->projectDir);
        } finally {
            unlink($path);
            rmdir($dir);
        }
    }

    public function test_rejects_routing_without_a_project_directory(): void
    {
        // A relative path with nothing to be relative to cannot be resolved later — refusing
        // it here beats a resolver that quietly finds no routing file at generation time.
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('project directory');

        TypeBridgeConfig::fromArray(['routing' => 'config/routes.yaml']);
    }

    public function test_rejects_non_string_routing(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('routing');

        TypeBridgeConfig::fromArray(['routing' => ''], sys_get_temp_dir());
    }

    public function test_the_routing_env_is_prod_unless_the_config_names_one(): void
    {
        self::assertSame('prod', TypeBridgeConfig::fromArray([])->routingEnv);
        self::assertSame('prod', TypeBridgeConfig::fromArray(['routing' => 'config/routes.yaml'], sys_get_temp_dir())->routePathResolver()?->env);

        $config = TypeBridgeConfig::fromArray(['routing' => 'config/routes.yaml', 'routingEnv' => 'staging'], sys_get_temp_dir());
        self::assertSame('staging', $config->routingEnv);
        self::assertSame('staging', $config->routePathResolver()?->env);
    }

    public function test_a_body_is_submitted_without_clear_missing_unless_the_config_says(): void
    {
        // Off, a field left out is held to what refuses its blank, as before the option was: an
        // application that submits with Symfony's default turns it on.
        self::assertFalse(TypeBridgeConfig::fromArray([])->clearMissing);
        self::assertTrue(TypeBridgeConfig::fromArray(['clearMissing' => true])->clearMissing);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('clearMissing');
        TypeBridgeConfig::fromArray(['clearMissing' => 'no']);
    }

    public function test_rejects_a_routing_env_that_names_none(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('routingEnv');

        TypeBridgeConfig::fromArray(['routingEnv' => '']);
    }

    public function test_parses_the_include_query_parameters(): void
    {
        $config = TypeBridgeConfig::fromArray([
            'includes' => ['query' => ['include' => 'Opt-in parts.', 'expand' => 'Records in place.']],
        ]);

        self::assertSame(['include' => 'Opt-in parts.', 'expand' => 'Records in place.'], $config->includes->query);
        self::assertSame([], TypeBridgeConfig::fromArray([])->includes->query);
    }

    public function test_rejects_an_include_query_parameter_without_a_description(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('includes.query');

        TypeBridgeConfig::fromArray(['includes' => ['query' => ['include', 'expand']]]);
    }

    public function test_parses_the_audiences(): void
    {
        $config = TypeBridgeConfig::fromArray(['audiences' => ['admin' => '/admin/', 'user' => '/']]);

        self::assertSame(['admin' => '/admin/', 'user' => '/'], $config->audiences->prefixes);
        self::assertFalse(TypeBridgeConfig::fromArray([])->audiences->configured());
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function badAudiences(): iterable
    {
        yield 'a list' => [['/admin/'], 'audience "0" must be a lower-case name'];
        yield 'a name in capitals' => [['Admin' => '/admin/'], 'audience "Admin" must be a lower-case name'];
        yield 'a prefix that is no path' => [['admin' => 'admin/'], 'audience "admin" must name the path prefix'];
        yield 'one prefix twice' => [['admin' => '/admin/', 'staff' => '/admin/'], 'audiences "admin" and "staff" both claim the path prefix "/admin/"'];
        yield 'not a map' => ['/admin/', 'must map each audience'];
    }

    #[DataProvider('badAudiences')]
    public function test_rejects_audiences_that_are_no_map_of_name_to_path_prefix(mixed $audiences, string $message): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);

        TypeBridgeConfig::fromArray(['audiences' => $audiences]);
    }

    public function test_parses_the_header_arguments(): void
    {
        $config = TypeBridgeConfig::fromArray(['mcpHeaderArguments' => [
            Account::class => ['name' => 'account_id', 'header' => 'X-Account', 'description' => ' The account to act on. '],
        ]]);

        self::assertEquals([new McpHeaderArgument(Account::class, 'account_id', 'X-Account', 'The account to act on.')], $config->mcpHeaderArguments);
        self::assertSame([], TypeBridgeConfig::fromArray([])->mcpHeaderArguments);

        $config = TypeBridgeConfig::fromArray(['mcpHeaderArguments' => [
            Account::class => ['name' => 'account_id', 'header' => 'X-Account', 'description' => 'The account to act on.', 'format' => 'uuid'],
        ]]);
        self::assertSame('uuid', $config->mcpHeaderArguments[0]->format);
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function badHeaderArguments(): iterable
    {
        $account = ['name' => 'account_id', 'header' => 'X-Account', 'description' => 'The account.'];

        yield 'a class that does not exist' => [['App\\Missing' => $account], 'keyed by a class that does not exist: "App\\Missing"'];
        yield 'a key it does not take' => [[Account::class => [...$account, 'required' => true]], 'takes `name`, `header`, `description` and `format`, and nothing else'];
        yield 'a name no argument has' => [[Account::class => [...$account, 'name' => 'account id']], '.name" must be the tool argument\'s name'];
        yield 'a header no request has' => [[Account::class => [...$account, 'header' => 'X Account']], '.header" must be an HTTP header\'s name'];
        yield 'no description' => [[Account::class => [...$account, 'description' => ' ']], '.description" must say what the argument is'];
        yield 'a format that is no name' => [[Account::class => [...$account, 'format' => '/^[0-9a-f-]+$/']], '.format" must be a JSON Schema string format'];
        yield 'one name for two classes' => [[Account::class => $account, TeamAccount::class => [...$account, 'header' => 'X-Team']], 'names the argument "account_id" for both'];
        yield 'one header for two classes' => [[Account::class => $account, TeamAccount::class => [...$account, 'name' => 'team_id', 'header' => 'x-account']], 'in the header "x-account"'];
        yield 'not a map' => ['X-Account', 'must map a controller argument\'s class'];
    }

    #[DataProvider('badHeaderArguments')]
    public function test_rejects_header_arguments_a_tool_could_not_take(mixed $arguments, string $message): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);

        TypeBridgeConfig::fromArray(['mcpHeaderArguments' => $arguments]);
    }
}
