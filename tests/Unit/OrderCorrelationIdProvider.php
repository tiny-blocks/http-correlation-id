<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Http\CorrelationId\Unit;

use TinyBlocks\Http\CorrelationId\CorrelationId;
use TinyBlocks\Http\CorrelationId\CorrelationIdProvider;

final readonly class OrderCorrelationIdProvider implements CorrelationIdProvider
{
    public function __construct(private string $value)
    {
    }

    public function generate(): CorrelationId
    {
        return new OrderCorrelationId(value: $this->value);
    }
}
