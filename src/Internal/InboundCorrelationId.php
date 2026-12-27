<?php

declare(strict_types=1);

namespace TinyBlocks\Http\CorrelationId\Internal;

use TinyBlocks\Http\CorrelationId\CorrelationId;
use TinyBlocks\Http\CorrelationId\CorrelationIdProvider;

final readonly class InboundCorrelationId
{
    private const string REUSABLE_SHAPE = '/^[A-Za-z0-9_.:;\/+=@|#~\-]{1,255}$/';

    private function __construct(private string $value)
    {
    }

    public static function from(string $headerLine): InboundCorrelationId
    {
        return new InboundCorrelationId(value: trim($headerLine));
    }

    public function orGeneratedBy(CorrelationIdProvider $provider): CorrelationId
    {
        return preg_match(self::REUSABLE_SHAPE, $this->value) === 1
            ? ResolvedCorrelationId::from(value: $this->value)
            : $provider->generate();
    }
}
