<?php

declare(strict_types=1);

namespace BEAR\EventSourcing\Tests\Fixture;

use JsonSerializable;
use Koriym\SemanticLogger\AbstractContext;

/** A resource_request whose context is taken as given: a missing or mistyped field stays as written */
final class RawResourceRequestContext extends AbstractContext implements JsonSerializable
{
    /** @psalm-suppress InvalidClassConstantType */
    public const TYPE = ResourceRequestContext::TYPE;

    /** @psalm-suppress InvalidClassConstantType */
    public const SCHEMA_URL = ResourceRequestContext::SCHEMA_URL;

    /** @param array<string, mixed> $context */
    public function __construct(
        private array $context,
    ) {
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->context;
    }
}
