<?php

declare(strict_types=1);

namespace PTGS\TypeBridge\Model;

/**
 * A tool argument sent in a request header ({@see \PTGS\TypeBridge\Config\McpHeaderArgument}), as
 * one tool takes it: required unless the controller argument it resolves may be null.
 */
final readonly class CollectedMcpHeader
{
    public function __construct(
        public string $name,
        public string $header,
        public string $description,
        public bool $required,
        public ?string $format = null,
    ) {}
}
