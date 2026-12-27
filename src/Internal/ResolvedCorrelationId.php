<?php

declare(strict_types=1);

namespace TinyBlocks\Http\CorrelationId\Internal;

use TinyBlocks\Http\CorrelationId\CorrelationId;

final readonly class ResolvedCorrelationId implements CorrelationId
{
    private function __construct(private string $value)
    {
    }

    public static function from(string $value): ResolvedCorrelationId
    {
        return new ResolvedCorrelationId(value: $value);
    }

    public function toString(): string
    {
        return $this->value;
    }
}
