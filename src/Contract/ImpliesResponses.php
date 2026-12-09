<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Contract;

/**
 * An attribute that makes the application answer an endpoint with responses of its own, whatever
 * the method does: an access gate that refuses a caller, say, which runs before the method and
 * answers for every endpoint that carries it.
 *
 * Such an attribute says which responses those are, and every endpoint carrying it has them in its
 * contract beside the ones its #[ApiResponses] lists, so none of them has to remember to list them.
 * It is read wherever it is on the endpoint: on the method, on the method's class, or on one of the
 * method's parameters.
 *
 * Each response is a class collected like any listed one, and an endpoint answers each status with
 * one class, so a response an attribute implies is one the endpoint lists already, or of a status
 * it doesn't.
 */
interface ImpliesResponses
{
    /**
     * The responses every endpoint carrying the attribute has in its contract.
     *
     * @return list<class-string<ApiResponse>>
     */
    public function impliedResponses(): array;
}
