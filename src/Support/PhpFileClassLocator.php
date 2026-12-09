<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Support;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RegexIterator;
use SplFileInfo;

final class PhpFileClassLocator
{
    /**
     * @return array<string, string> fully-qualified class-like name => file path
     */
    public function classesIn(string $directory): array
    {
        $classes = [];

        $iterator = new RegexIterator(
            new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory)),
            '/^.+\.php$/i',
        );

        foreach ($iterator as $fileInfo) {
            if (!$fileInfo instanceof SplFileInfo) {
                continue;
            }

            $file = $fileInfo->getPathname();
            $content = file_get_contents($file);
            if (false === $content) {
                continue;
            }

            $className = $this->classNameIn($content);
            if (null !== $className) {
                $classes[$className] = $file;
            }
        }

        ksort($classes);

        return $classes;
    }

    /**
     * Each short class name with the classes that have it, for resolving a name written without
     * its namespace.
     *
     * @param list<string> $classNames
     *
     * @return array<string, list<string>>
     */
    public function shortNameMap(array $classNames): array
    {
        $map = [];
        foreach ($classNames as $className) {
            $map[ClassNames::short($className)][] = $className;
        }

        return $map;
    }

    /**
     * Whether a class, interface or trait this locator found can actually be loaded in the current
     * install. The one rule every collector asks.
     *
     * A source tree carries classes that only exist for some installs: a PHPStan rule or
     * extension kept under src/ implements interfaces from a require-dev package, so in a
     * --no-dev image its declaration throws (`Interface "PHPStan\..." not found`). Such a
     * class cannot be part of the running application, so it cannot carry a contract
     * either — skipping it is what Symfony's own DI resource scan does with the same class.
     *
     * @phpstan-assert-if-true class-string $className
     */
    public function isLoadable(string $className): bool
    {
        return self::loads($className);
    }

    /**
     * The one loadability rule ({@see self::isLoadable()}), for a caller with no locator to ask.
     *
     * @phpstan-assert-if-true class-string $className
     */
    public static function loads(string $className): bool
    {
        try {
            // The autoloader is asked once: what it loaded is an interface or a trait if not a class.
            return class_exists($className) || interface_exists($className, false) || trait_exists($className, false);
        } catch (\Error) {
            return false;
        }
    }

    /**
     * Whether the name is an enum this install can load: asked without loading one whose
     * declaration throws ({@see self::loads()}).
     *
     * @phpstan-assert-if-true class-string<\UnitEnum> $className
     */
    public static function loadsEnum(string $className): bool
    {
        return self::loads($className) && enum_exists($className);
    }

    /**
     * Extracts the first declared class-like's fully-qualified name via the PHP
     * tokenizer, so keywords appearing in comments, docblocks, or strings (e.g.
     * "the enum Foo convention") never get misread as a declaration.
     */
    private function classNameIn(string $content): ?string
    {
        $tokenStream = token_get_all($content);
        $total = \count($tokenStream);
        $namespace = '';

        for ($i = 0; $i < $total; ++$i) {
            $token = $tokenStream[$i];
            if (!\is_array($token)) {
                continue;
            }

            if (\T_NAMESPACE === $token[0]) {
                $namespace = $this->readName($tokenStream, $i + 1);

                continue;
            }

            if (\in_array($token[0], [\T_CLASS, \T_INTERFACE, \T_TRAIT, \T_ENUM], true)) {
                $previous = $tokenStream[$i - 1] ?? null;
                if (\T_CLASS === $token[0] && \is_array($previous) && \T_DOUBLE_COLON === $previous[0]) {
                    continue; // `::class`, not a declaration
                }

                $name = $this->readDeclaredName($tokenStream, $i + 1);
                if (null !== $name) {
                    return '' !== $namespace ? $namespace . '\\' . $name : $name;
                }
            }
        }

        return null;
    }

    /**
     * @param list<array{int, string, int}|string> $tokenStream
     */
    private function readName(array $tokenStream, int $start): string
    {
        $name = '';
        for ($i = $start, $total = \count($tokenStream); $i < $total; ++$i) {
            $token = $tokenStream[$i];
            if (\is_array($token) && \T_WHITESPACE === $token[0]) {
                continue;
            }
            if (\is_array($token) && \in_array($token[0], [\T_STRING, \T_NS_SEPARATOR, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED], true)) {
                $name .= $token[1];

                continue;
            }

            break;
        }

        return $name;
    }

    /**
     * @param list<array{int, string, int}|string> $tokenStream
     */
    private function readDeclaredName(array $tokenStream, int $start): ?string
    {
        for ($i = $start, $total = \count($tokenStream); $i < $total; ++$i) {
            $token = $tokenStream[$i];
            if (\is_array($token) && \T_WHITESPACE === $token[0]) {
                continue;
            }
            if (\is_array($token) && \T_STRING === $token[0]) {
                return $token[1];
            }

            return null; // anonymous class or unexpected token
        }

        return null;
    }
}
