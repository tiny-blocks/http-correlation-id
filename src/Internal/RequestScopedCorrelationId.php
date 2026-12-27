<?php

declare(strict_types=1);

namespace TinyBlocks\Http\CorrelationId\Internal;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TinyBlocks\Http\CorrelationId\CorrelationId;

final class RequestScopedCorrelationId implements CorrelationId
{
    private ?CorrelationId $latest = null;

    /** @var array<int, CorrelationId> */
    private array $inFlight = [];

    public function toString(): string
    {
        return ($this->latest?->toString() ?? '');
    }

    public function keptDuring(
        RequestHandlerInterface $handler,
        ServerRequestInterface $request,
        CorrelationId $correlationId
    ): ResponseInterface {
        $this->latest = $correlationId;
        $this->inFlight[] = $correlationId;
        $position = array_key_last($this->inFlight);

        try {
            return $handler->handle($request);
        } finally {
            unset($this->inFlight[$position]);
            $this->latest = (array_last($this->inFlight) ?? $correlationId);
        }
    }
}
