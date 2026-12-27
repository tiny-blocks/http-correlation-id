<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Http\CorrelationId\Unit;

use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TinyBlocks\Http\CorrelationId\CorrelationIdMiddleware;

final readonly class NestingHandler implements RequestHandlerInterface
{
    public function __construct(private ServerRequestInterface $nested, private CorrelationIdMiddleware $middleware)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $correlationId = $this->middleware->correlationId();
        $before = $correlationId->toString();
        $response = $this->middleware->process($this->nested, new CapturingHandler());

        return new Response(200, [
            'Identifiers' => [$before, $response->getHeaderLine('Correlation-Id'), $correlationId->toString()]
        ]);
    }
}
