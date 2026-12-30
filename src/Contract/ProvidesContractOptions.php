<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Contract;

/**
 * A contract form type that needs options from its controller, such as the account whose currency
 * an amount is in.
 *
 * TypeBridge builds a form to read its fields, with no request or controller to take options from.
 * It builds this one with those it provides here, so the form can require them: a controller that
 * forgets one gets an error, not a form that makes do without. They reach no request, and don't
 * stand in for what a form passes to the forms it holds.
 */
interface ProvidesContractOptions
{
    /**
     * The options to read the form with. Any value the form takes will do, as long as the fields come
     * out as a request's would.
     *
     * @return array<string, mixed>
     */
    public static function contractOptions(): array;
}
