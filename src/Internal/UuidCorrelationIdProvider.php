<?php

declare(strict_types=1);

namespace TinyBlocks\Http\CorrelationId\Internal;

use TinyBlocks\Http\CorrelationId\CorrelationId;
use TinyBlocks\Http\CorrelationId\CorrelationIdProvider;
use TinyBlocks\Http\CorrelationId\TextCorrelationId;
use TinyBlocks\Uuid\UuidV7;

final readonly class UuidCorrelationIdProvider implements CorrelationIdProvider
{
    public function generate(): CorrelationId
    {
        return TextCorrelationId::from(value: UuidV7::generate()->toString());
    }
}
