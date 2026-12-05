<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Config;

use RuntimeException;

/**
 * Who each endpoint is for, by the path it is served at: audience name => path prefix, as
 * `['admin' => '/admin/', 'customer' => '/']`. The longest prefix a path starts with names its
 * audience, so a catch-all `/` and a narrower `/admin/` can be written in either order.
 *
 * An audience is the set of clients an endpoint is published to: an MCP tool is listed only to
 * its own audience's clients, so a staff tool is never offered on a customer connection. With no
 * audiences configured, an endpoint has none, and the manifest says nothing of it.
 */
final readonly class Audiences
{
    private const string NAME = '/^[a-z][a-z0-9_-]*$/';

    /**
     * @param array<string, string> $prefixes audience name => the path prefix its endpoints are served under
     */
    public function __construct(
        public array $prefixes = [],
    ) {}

    public static function fromArray(mixed $config): self
    {
        if (!\is_array($config)) {
            throw new RuntimeException('TypeBridge config key "audiences" must map each audience\'s name to the path prefix its endpoints are served under, as `[\'admin\' => \'/admin/\', \'customer\' => \'/\']`.');
        }

        $prefixes = [];
        foreach ($config as $name => $prefix) {
            if (!\is_string($name) || 1 !== preg_match(self::NAME, $name)) {
                throw new RuntimeException(\sprintf('TypeBridge audience "%s" must be a lower-case name: a letter, then letters, digits, "_" or "-".', \is_string($name) ? $name : (string)$name));
            }
            if (!\is_string($prefix) || !str_starts_with($prefix, '/')) {
                throw new RuntimeException(\sprintf('TypeBridge audience "%s" must name the path prefix its endpoints are served under, starting with "/".', $name));
            }
            $claimant = array_search($prefix, $prefixes, true);
            if (false !== $claimant) {
                throw new RuntimeException(\sprintf('TypeBridge audiences "%s" and "%s" both claim the path prefix "%s": a path has one audience.', $claimant, $name, $prefix));
            }
            $prefixes[$name] = $prefix;
        }

        return new self($prefixes);
    }

    public function configured(): bool
    {
        return [] !== $this->prefixes;
    }

    /**
     * The audience a path is served to: the one whose prefix is the longest the path starts with,
     * or null when none is, which an application that configures audiences has left unsaid.
     */
    public function of(string $path): ?string
    {
        $audience = null;
        $longest = -1;
        foreach ($this->prefixes as $name => $prefix) {
            if (str_starts_with($path, $prefix) && \strlen($prefix) > $longest) {
                $audience = $name;
                $longest = \strlen($prefix);
            }
        }

        return $audience;
    }
}
