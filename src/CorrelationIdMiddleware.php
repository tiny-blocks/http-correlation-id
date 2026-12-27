<?php

declare(strict_types=1);

namespace TinyBlocks\Http\CorrelationId;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TinyBlocks\Http\CorrelationId\Exceptions\HeaderNameIsInvalid;
use TinyBlocks\Http\CorrelationId\Internal\CorrelationIdHeader;
use TinyBlocks\Http\CorrelationId\Internal\RequestScopedCorrelationId;
use TinyBlocks\Http\CorrelationId\Internal\UuidCorrelationIdProvider;

/**
 * PSR-15 middleware that reads or generates a correlation identifier, gives it to the handler as a request
 * attribute and as the <code>Correlation-Id</code> request header, exposes it through
 * {@see CorrelationIdMiddleware::correlationId()}, and returns it in the same header of the response.
 *
 * <p>An inbound identifier is reused only when it has at most 255 characters, each one a letter, a digit,
 * or one of <code>- _ . : ; / + = @ | # ~</code>. Any other value is replaced by a generated identifier and
 * never fails the request.</p>
 */
final readonly class CorrelationIdMiddleware implements MiddlewareInterface
{
    /**
     * Name of the header carrying the correlation ID on requests and responses, unless
     * {@see CorrelationIdMiddleware::withHeaderName()} gives another. Use it when propagating the identifier to
     * outbound requests, so the name never drifts across services.
     */
    public const string HEADER_NAME = 'Correlation-Id';

    /**
     * Name of the request attribute carrying the resolved {@see CorrelationId}.
     */
    public const string ATTRIBUTE_NAME = 'correlationId';

    private function __construct(
        private CorrelationIdHeader $header,
        private CorrelationIdProvider $provider,
        private RequestScopedCorrelationId $correlationId
    ) {
    }

    /**
     * Builds a CorrelationIdMiddleware from an optional correlation ID provider.
     *
     * @param CorrelationIdProvider $provider The strategy used to generate a new correlation ID when the
     *                                        request carries none that can be reused. Defaults to a UUID v7 provider.
     * @return CorrelationIdMiddleware The configured middleware instance.
     */
    public static function build(
        CorrelationIdProvider $provider = new UuidCorrelationIdProvider()
    ): CorrelationIdMiddleware {
        return new CorrelationIdMiddleware(
            header: CorrelationIdHeader::named(name: self::HEADER_NAME),
            provider: $provider,
            correlationId: new RequestScopedCorrelationId()
        );
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $correlationId = $this->header->readFrom(request: $request)->orGeneratedBy(provider: $this->provider);

        $response = $this->correlationId->keptDuring(
            handler: $handler,
            request: $this->header->writtenTo(
                message: $request->withAttribute(self::ATTRIBUTE_NAME, $correlationId),
                correlationId: $correlationId
            ),
            correlationId: $correlationId
        );

        return $this->header->writtenTo(message: $response, correlationId: $correlationId);
    }

    /**
     * Returns the correlation ID of the request in flight.
     *
     * <p>The returned instance is stable across the middleware's lifetime and reflects, at read time,
     * the identifier resolved for the request being handled. A request handled inside another one gives the
     * identifier of the outer request back when it ends. Between two requests it reads the identifier of the
     * last one, and an empty string before any request was handled. Share it with outbound boundaries (HTTP
     * clients, message payloads, loggers) to propagate the identifier.</p>
     *
     * @return CorrelationId The correlation ID of the request in flight.
     */
    public function correlationId(): CorrelationId
    {
        return $this->correlationId;
    }

    /**
     * Returns a copy of the CorrelationIdMiddleware with the header name replaced.
     *
     * <p>The identifier is read from this header, given to the handler in it, and returned in it. The copy shares
     * the instance returned by {@see CorrelationIdMiddleware::correlationId()}.</p>
     *
     * @param string $headerName The name of the header carrying the correlation ID, such as <code>X-Request-ID</code>.
     * @return CorrelationIdMiddleware A new instance with the header name replaced.
     * @throws HeaderNameIsInvalid If the name is not a token of RFC 9110.
     */
    public function withHeaderName(string $headerName): CorrelationIdMiddleware
    {
        return new CorrelationIdMiddleware(
            header: CorrelationIdHeader::named(name: $headerName),
            provider: $this->provider,
            correlationId: $this->correlationId
        );
    }
}
