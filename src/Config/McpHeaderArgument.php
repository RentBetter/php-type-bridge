<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Config;

use RuntimeException;

/**
 * A tool argument the application reads from a request header rather than the path, the query or
 * the body: the record a controller argument of `class` is resolved from, named by its id. An
 * application whose value resolver reads an `Account $account` argument from `X-Account` declares
 * it once — `Account::class => ['name' => 'account_id', 'header' => 'X-Account', 'description' => …]`
 * — and every #[McpTool] whose method takes an `Account` publishes `account_id` in its input schema,
 * required unless the method's parameter may be left null, and names the header to send it in, so
 * an MCP runtime sends it there without knowing anything of accounts. A `format` (`'uuid'`) is
 * published with it, so the runtime refuses a value that could name no record.
 */
final readonly class McpHeaderArgument
{
    private const string ARGUMENT = '/^[A-Za-z_][A-Za-z0-9_]*$/';

    /** An HTTP header's name: RFC 9110's token, less what no one names a header with. */
    private const string HEADER = '/^[A-Za-z0-9][A-Za-z0-9-]*$/';

    /** A JSON Schema string format's name, as "uuid" or "date-time". */
    private const string FORMAT = '/^[a-z][a-z0-9-]*$/D';

    /**
     * @param class-string $class       the type of the controller argument the header is read for; a
     *                                  method taking one of it, or of a class extending it, takes the argument
     * @param string       $name        the tool argument's name
     * @param string       $header      the HTTP header the runtime sends its value in
     * @param string       $description what a model is told the argument is, and where it finds a value
     * @param string|null  $format      the JSON Schema `format` its values have, where they have one
     */
    public function __construct(
        public string $class,
        public string $name,
        public string $header,
        public string $description,
        public ?string $format = null,
    ) {}

    /**
     * @return list<self>
     */
    public static function listFromArray(mixed $config): array
    {
        if (!\is_array($config)) {
            throw new RuntimeException('TypeBridge config key "mcpHeaderArguments" must map a controller argument\'s class to the tool argument read from a header for it: `[Account::class => [\'name\' => \'account_id\', \'header\' => \'X-Account\', \'description\' => \'…\']]`.');
        }

        $arguments = [];
        $names = [];
        $headers = [];
        foreach ($config as $class => $entry) {
            if (!\is_string($class) || (!class_exists($class) && !interface_exists($class))) {
                throw new RuntimeException(\sprintf('TypeBridge config key "mcpHeaderArguments" is keyed by a class that does not exist: "%s".', \is_string($class) ? $class : (string)$class));
            }
            if (!\is_array($entry) || [] !== array_diff(array_keys($entry), ['name', 'header', 'description', 'format'])) {
                throw new RuntimeException(\sprintf('TypeBridge config key "mcpHeaderArguments.%s" takes `name`, `header`, `description` and `format`, and nothing else.', $class));
            }

            $name = $entry['name'] ?? null;
            if (!\is_string($name) || 1 !== preg_match(self::ARGUMENT, $name)) {
                throw new RuntimeException(\sprintf('TypeBridge config key "mcpHeaderArguments.%s.name" must be the tool argument\'s name: a letter or "_", then letters, digits or "_".', $class));
            }
            $header = $entry['header'] ?? null;
            if (!\is_string($header) || 1 !== preg_match(self::HEADER, $header)) {
                throw new RuntimeException(\sprintf('TypeBridge config key "mcpHeaderArguments.%s.header" must be an HTTP header\'s name, as "X-Account".', $class));
            }
            $description = $entry['description'] ?? null;
            if (!\is_string($description) || '' === trim($description)) {
                throw new RuntimeException(\sprintf('TypeBridge config key "mcpHeaderArguments.%s.description" must say what the argument is, and where a model finds a value for it.', $class));
            }
            $format = $entry['format'] ?? null;
            if (null !== $format && (!\is_string($format) || 1 !== preg_match(self::FORMAT, $format))) {
                throw new RuntimeException(\sprintf('TypeBridge config key "mcpHeaderArguments.%s.format" must be a JSON Schema string format, as "uuid".', $class));
            }
            if (isset($names[$name])) {
                throw new RuntimeException(\sprintf('TypeBridge config key "mcpHeaderArguments" names the argument "%s" for both "%s" and "%s": a tool could take it twice.', $name, $names[$name], $class));
            }
            if (isset($headers[strtolower($header)])) {
                throw new RuntimeException(\sprintf('TypeBridge config key "mcpHeaderArguments" sends both "%s" and "%s" in the header "%s": a request can carry one value there.', $headers[strtolower($header)], $class, $header));
            }
            $names[$name] = $class;
            $headers[strtolower($header)] = $class;

            $arguments[] = new self($class, $name, $header, trim($description), $format);
        }

        return $arguments;
    }
}
