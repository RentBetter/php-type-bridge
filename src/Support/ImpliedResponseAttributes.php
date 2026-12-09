<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Support;

use PTGS\TypeBridge\Contract\ApiResponse;
use PTGS\TypeBridge\Contract\ImpliesResponses;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;

/**
 * The responses the attributes on an endpoint imply ({@see ImpliesResponses}): those on its class,
 * on the method, then on each of the method's parameters in turn. One reader for the collector and
 * the rules, so the contract they check is the one that is generated.
 */
final class ImpliedResponseAttributes
{
    /** @var array<string, bool> by attribute class, whether it implies responses */
    private static array $implying = [];

    private function __construct() {}

    /**
     * Each response implied, with the attribute that implies it and where that is, for an error to
     * name (`#[Boundary] on $property`).
     *
     * Every attribute on the endpoint is asked by its name, so one whose class can't load in this
     * install implies nothing ({@see PhpFileClassLocator::loads()}).
     *
     * @param ReflectionClass<object> $class the endpoint's class: the one routed, which is the
     *        method's own or one inheriting it
     *
     * @return list<array{response: class-string<ApiResponse>, by: string}>
     *
     * @throws RuntimeException naming the endpoint, where an attribute implying responses is one PHP
     *         can't build
     */
    public static function of(ReflectionClass $class, ReflectionMethod $method): array
    {
        $holders = [['its class', $class], ['the method', $method]];
        foreach ($method->getParameters() as $parameter) {
            $holders[] = ['$' . $parameter->getName(), $parameter];
        }

        $implied = [];
        foreach ($holders as [$where, $holder]) {
            foreach ($holder->getAttributes() as $attribute) {
                if (!self::implies($attribute->getName())) {
                    continue;
                }

                $by = \sprintf('#[%s] on %s', ClassNames::short($attribute->getName()), $where);
                try {
                    /** @var ImpliesResponses $instance */
                    $instance = $attribute->newInstance();
                } catch (\Error $error) {
                    // One placed where it can't go, repeated, or given a wrong argument fails in PHP
                    // itself, naming the attribute class and not the endpoint.
                    throw new RuntimeException(\sprintf(
                        'Endpoint "%s::%s" has %s, which PHP can\'t build (%s).',
                        $class->getName(),
                        $method->getName(),
                        $by,
                        $error->getMessage(),
                    ), previous: $error);
                }

                foreach ($instance->impliedResponses() as $response) {
                    $implied[] = ['response' => $response, 'by' => $by];
                }
            }
        }

        return $implied;
    }

    /**
     * Whether the attribute implies responses: asked of its name, without loading one whose
     * declaration throws in this install.
     */
    private static function implies(string $name): bool
    {
        // Asked of every attribute on every endpoint, and by the rules of every method: the
        // autoloader once a name.
        return self::$implying[$name] ??= PhpFileClassLocator::loads($name) && is_a($name, ImpliesResponses::class, true);
    }
}
