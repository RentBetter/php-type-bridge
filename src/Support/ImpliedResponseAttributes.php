<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Support;

use PTGS\TypeBridge\Contract\ApiResponse;
use PTGS\TypeBridge\Contract\ImpliesResponses;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionMethod;

/**
 * The responses the attributes on an endpoint imply ({@see ImpliesResponses}): those on its class,
 * on the method, then on each of the method's parameters in turn. One reader for the collector and
 * the rules, so the contract they check is the one that is generated.
 */
final class ImpliedResponseAttributes
{
    private function __construct() {}

    /**
     * Each response implied, with the attribute that implies it and where that is, for an error to
     * name (`#[Boundary] on $property`).
     *
     * @param ReflectionClass<object> $class the endpoint's class: the one routed, which is the
     *        method's own or one inheriting it
     *
     * @return list<array{response: class-string<ApiResponse>, by: string}>
     */
    public static function of(ReflectionClass $class, ReflectionMethod $method): array
    {
        $holders = [['its class', $class], ['the method', $method]];
        foreach ($method->getParameters() as $parameter) {
            $holders[] = ['$' . $parameter->getName(), $parameter];
        }

        $implied = [];
        foreach ($holders as [$where, $holder]) {
            foreach ($holder->getAttributes(ImpliesResponses::class, ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
                $by = \sprintf('#[%s] on %s', ClassNames::short($attribute->getName()), $where);
                foreach ($attribute->newInstance()->impliedResponses() as $response) {
                    $implied[] = ['response' => $response, 'by' => $by];
                }
            }
        }

        return $implied;
    }
}
