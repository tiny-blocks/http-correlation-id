<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Http\CorrelationId\Unit;

use DomainException;
use Fiber;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TinyBlocks\Http\CorrelationId\CorrelationId;
use TinyBlocks\Http\CorrelationId\CorrelationIdMiddleware;
use TinyBlocks\Http\CorrelationId\CorrelationIdProvider;
use TinyBlocks\Http\CorrelationId\Exceptions\HeaderNameIsInvalid;

final class CorrelationIdMiddlewareTest extends TestCase
{
    private const string UUID_V7_PATTERN =
        '/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i';

    public function testIdentifierWhenGeneratedThenItIsAUuidV7(): void
    {
        /** @Given a request without the Correlation-Id header */
        $request = new ServerRequest('GET', '/');

        /** @And a middleware using the default provider */
        $middleware = CorrelationIdMiddleware::build();

        /** @And a handler that captures the request */
        $handler = new CapturingHandler();

        /** @When the middleware processes the request */
        $middleware->process($request, $handler);

        /** @Then the generated value should match the UUID v7 format */
        $correlationId = $handler->capturedCorrelationId();

        self::assertNotNull($correlationId);
        self::assertMatchesRegularExpression(self::UUID_V7_PATTERN, $correlationId->toString());
    }

    public function testIdentifierWhenHeaderIsPresentThenReused(): void
    {
        /** @Given an existing correlation ID carried in the request header */
        $existingCorrelationId = 'req-abc-123';

        /** @And a request with that Correlation-Id header */
        $request = new ServerRequest('GET', '/', ['Correlation-Id' => $existingCorrelationId]);

        /** @And a middleware using the default provider */
        $middleware = CorrelationIdMiddleware::build();

        /** @And a handler that captures the request */
        $handler = new CapturingHandler();

        /** @When the middleware processes the request */
        $response = $middleware->process($request, $handler);

        /** @Then the existing correlation ID should be preserved in the request attribute */
        $correlationId = $handler->capturedCorrelationId();

        self::assertNotNull($correlationId);
        self::assertSame($existingCorrelationId, $correlationId->toString());

        /** @And the response should contain the same Correlation-Id header */
        self::assertSame($existingCorrelationId, $response->getHeaderLine('Correlation-Id'));
    }

    public function testIdentifierWhenHeaderIsEmptyThenGenerated(): void
    {
        /** @Given a request with an empty Correlation-Id header */
        $request = new ServerRequest('GET', '/', ['Correlation-Id' => '']);

        /** @And a middleware using the default provider */
        $middleware = CorrelationIdMiddleware::build();

        /** @And a handler that captures the request */
        $handler = new CapturingHandler();

        /** @When the middleware processes the request */
        $response = $middleware->process($request, $handler);

        /** @Then a new correlation ID should be generated */
        $correlationId = $handler->capturedCorrelationId();

        self::assertNotNull($correlationId);
        self::assertNotEmpty($correlationId->toString());

        /** @And the response should contain the generated Correlation-Id */
        self::assertTrue($response->hasHeader('Correlation-Id'));
        self::assertSame($correlationId->toString(), $response->getHeaderLine('Correlation-Id'));
    }

    public function testIdentifierWhenHeaderIsMissingThenGenerated(): void
    {
        /** @Given a request without the Correlation-Id header */
        $request = new ServerRequest('GET', '/');

        /** @And a middleware using the default provider */
        $middleware = CorrelationIdMiddleware::build();

        /** @And a handler that captures the request */
        $handler = new CapturingHandler();

        /** @When the middleware processes the request */
        $response = $middleware->process($request, $handler);

        /** @Then a correlation ID should be generated and set as a request attribute */
        $correlationId = $handler->capturedCorrelationId();

        self::assertNotNull($correlationId);
        self::assertNotEmpty($correlationId->toString());

        /** @And the response should contain the generated Correlation-Id header */
        self::assertTrue($response->hasHeader('Correlation-Id'));
        self::assertSame($correlationId->toString(), $response->getHeaderLine('Correlation-Id'));
    }

    #[DataProvider('refusedCorrelationIdsDataProvider')]
    public function testIdentifierWhenHeaderIsRefusedThenGenerated(string $headerValue): void
    {
        /** @Given a request whose Correlation-Id header does not have a shape that can be reused */
        $request = new ServerRequest('GET', '/', ['Correlation-Id' => $headerValue]);

        /** @And a handler that captures the request */
        $handler = new CapturingHandler();

        /** @When the middleware processes the request */
        $response = CorrelationIdMiddleware::build()->process($request, $handler);

        /** @Then a generated correlation ID replaces the refused value */
        self::assertMatchesRegularExpression(self::UUID_V7_PATTERN, $response->getHeaderLine('Correlation-Id'));

        /** @And the handler receives the generated correlation ID */
        self::assertSame($response->getHeaderLine('Correlation-Id'), $handler->capturedCorrelationId()?->toString());
    }

    public function testHeaderNameWhenReplacedThenTheProviderIsKept(): void
    {
        /** @Given a middleware with a custom provider and another header name */
        $middleware = CorrelationIdMiddleware::build(provider: new OrderCorrelationIdProvider(value: 'orders-1'))
            ->withHeaderName(headerName: 'X-Request-ID');

        /** @And a handler that captures the request */
        $handler = new CapturingHandler();

        /** @When the middleware processes a request without that header */
        $response = $middleware->process(new ServerRequest('GET', '/'), $handler);

        /** @Then the identifier of the custom provider is returned */
        self::assertSame('orders-1', $response->getHeaderLine('X-Request-ID'));

        /** @And the handler receives it in that header */
        self::assertSame('orders-1', $handler->capturedHeaderLine(name: 'X-Request-ID'));
    }

    #[DataProvider('reusedCorrelationIdsDataProvider')]
    public function testIdentifierWhenHeaderHasASafeShapeThenReused(string $headerValue): void
    {
        /** @Given a request whose Correlation-Id header has the shape of a real identifier */
        $request = new ServerRequest('GET', '/', ['Correlation-Id' => $headerValue]);

        /** @And a handler that captures the request */
        $handler = new CapturingHandler();

        /** @When the middleware processes the request */
        $response = CorrelationIdMiddleware::build()->process($request, $handler);

        /** @Then the correlation ID is echoed unchanged */
        self::assertSame($headerValue, $response->getHeaderLine('Correlation-Id'));

        /** @And the handler receives it unchanged */
        self::assertSame($headerValue, $handler->capturedCorrelationId()?->toString());
    }

    public function testCorrelationIdWhenNoRequestWasHandledThenEmpty(): void
    {
        /** @Given a middleware no request has gone through yet */
        $middleware = CorrelationIdMiddleware::build();

        /** @When the correlation ID of the request in flight is read */
        $value = $middleware->correlationId()->toString();

        /** @Then the value should be empty */
        self::assertSame('', $value);
    }

    public function testCorrelationIdWhenHeaderIsPresentThenReadsItsValue(): void
    {
        /** @Given an existing correlation ID carried in the request header */
        $existingCorrelationId = 'req-in-flight-42';

        /** @And a middleware using the default provider */
        $middleware = CorrelationIdMiddleware::build();

        /** @When the middleware processes a request with that Correlation-Id header */
        $middleware->process(
            new ServerRequest('GET', '/', ['Correlation-Id' => $existingCorrelationId]),
            new CapturingHandler()
        );

        /** @Then the correlation ID of the request in flight should expose the header value */
        self::assertSame($existingCorrelationId, $middleware->correlationId()->toString());
    }

    public function testIdentifierWhenHeaderIsWhitespaceOnlyThenGenerated(): void
    {
        /** @Given the whitespace-only value that will be returned for the Correlation-Id header */
        $whitespaceValue = '   ';

        /** @And a real request used as a fallback for other header lookups */
        $request = new ServerRequest('GET', '/');

        /** @And a stub request that returns whitespace for the Correlation-Id header */
        $stubbedRequest = $this->createStub(ServerRequestInterface::class);

        /** @And the stub is configured to return the whitespace value for the Correlation-Id header */
        $stubbedRequest->method('getHeaderLine')
            ->willReturnCallback(function (string $name) use ($whitespaceValue, $request): string {
                if (strcasecmp($name, 'Correlation-Id') === 0) {
                    return $whitespaceValue;
                }
                return $request->getHeaderLine($name);
            });

        /** @And the stub is configured to delegate withAttribute to the real request */
        $stubbedRequest->method('withAttribute')
            ->willReturnCallback(function (string $name, mixed $value) use ($request): ServerRequestInterface {
                return $request->withAttribute($name, $value);
            });

        /** @And a middleware using the default provider */
        $middleware = CorrelationIdMiddleware::build();

        /** @And a handler that captures the request */
        $handler = new CapturingHandler();

        /** @When the middleware processes the request */
        $response = $middleware->process($stubbedRequest, $handler);

        /** @Then a new correlation ID should be generated instead of using the whitespace */
        $correlationId = $handler->capturedCorrelationId();

        self::assertNotNull($correlationId);
        self::assertNotSame($whitespaceValue, $correlationId->toString());
        self::assertNotEmpty($correlationId->toString());

        /** @And the response should contain the generated Correlation-Id */
        self::assertTrue($response->hasHeader('Correlation-Id'));
        self::assertSame($correlationId->toString(), $response->getHeaderLine('Correlation-Id'));
    }

    public function testResponseWhenItHasOtherHeadersThenTheyArePreserved(): void
    {
        /** @Given a request without the Correlation-Id header */
        $request = new ServerRequest('GET', '/');

        /** @And a middleware using the default provider */
        $middleware = CorrelationIdMiddleware::build();

        /** @And a handler that returns a response with an existing custom header */
        $handler = new CapturingHandler(
            response: new Response(
                status: 200,
                headers: ['Custom-Header' => 'custom-value']
            )
        );

        /** @When the middleware processes the request */
        $response = $middleware->process($request, $handler);

        /** @Then the existing response header should be preserved */
        self::assertSame('custom-value', $response->getHeaderLine('Custom-Header'));

        /** @And the Correlation-Id header should also be present */
        self::assertTrue($response->hasHeader('Correlation-Id'));
    }

    public function testCorrelationIdWhenTheHandlerRunsThenAlreadyAssigned(): void
    {
        /** @Given a middleware using the default provider */
        $middleware = CorrelationIdMiddleware::build();

        /** @And a handler that records the correlation ID of the request in flight at handling time */
        $handler = new readonly class ($middleware->correlationId()) implements RequestHandlerInterface {
            public function __construct(private CorrelationId $correlationId)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(status: 200, headers: ['Seen-By-Handler' => $this->correlationId->toString()]);
            }
        };

        /** @When the middleware processes a request without the Correlation-Id header */
        $response = $middleware->process(new ServerRequest('GET', '/'), $handler);

        /** @Then the handler should have observed the correlation ID already assigned */
        self::assertNotSame('', $response->getHeaderLine('Seen-By-Handler'));
        self::assertSame($response->getHeaderLine('Correlation-Id'), $response->getHeaderLine('Seen-By-Handler'));
    }

    #[DataProvider('invalidHeaderNamesDataProvider')]
    public function testHeaderNameWhenItIsNotATokenThenHeaderNameIsInvalid(string $headerName): void
    {
        /** @Given a middleware with the default header name */
        $middleware = CorrelationIdMiddleware::build();

        /** @Then an exception indicating that the name is not a token is raised */
        $this->expectException(HeaderNameIsInvalid::class);
        $this->expectExceptionMessage(sprintf('Header name must be a token of RFC 9110, got <%s>.', $headerName));

        /** @When the header name is replaced by the one of the data set */
        $middleware->withHeaderName(headerName: $headerName);
    }

    public function testIdentifierWhenTwoRequestsHaveNoneThenEachGetsItsOwn(): void
    {
        /** @Given a middleware using the default provider */
        $middleware = CorrelationIdMiddleware::build();

        /** @And a first request without the Correlation-Id header */
        $firstRequest = new ServerRequest('GET', '/first');

        /** @And a second request without the Correlation-Id header */
        $secondRequest = new ServerRequest('GET', '/second');

        /** @And a handler for the first request */
        $firstHandler = new CapturingHandler();

        /** @And a handler for the second request */
        $secondHandler = new CapturingHandler();

        /** @When the middleware processes the first request */
        $middleware->process($firstRequest, $firstHandler);

        /** @And the middleware processes the second request */
        $middleware->process($secondRequest, $secondHandler);

        /** @Then each request should have received a different correlation ID */
        $firstCorrelationId = $firstHandler->capturedCorrelationId();
        $secondCorrelationId = $secondHandler->capturedCorrelationId();

        self::assertNotNull($firstCorrelationId);
        self::assertNotNull($secondCorrelationId);
        self::assertNotSame($firstCorrelationId->toString(), $secondCorrelationId->toString());
    }

    public function testIdentifiersWhenManyAreGeneratedThenDistinctAndInOrder(): void
    {
        /** @Given a middleware using the default provider */
        $middleware = CorrelationIdMiddleware::build();

        /** @When the middleware processes many requests without the Correlation-Id header */
        $identifiers = array_map(
            static fn(): string => $middleware
                ->process(new ServerRequest('GET', '/'), new CapturingHandler())
                ->getHeaderLine('Correlation-Id'),
            range(1, 500)
        );

        /** @Then each identifier comes after the one before, so none is repeated */
        self::assertSame([], array_filter(
            range(1, 499),
            static fn(int $position): bool => strcmp($identifiers[($position - 1)], $identifiers[$position]) >= 0
        ));
    }

    public function testAttributeWhenTheHandlerRunsThenSameAsTheResponseHeader(): void
    {
        /** @Given a request without the Correlation-Id header */
        $request = new ServerRequest('GET', '/');

        /** @And a middleware using the default provider */
        $middleware = CorrelationIdMiddleware::build();

        /** @And a handler that captures the request */
        $handler = new CapturingHandler();

        /** @When the middleware processes the request */
        $response = $middleware->process($request, $handler);

        /** @Then the attribute value should match the response header */
        $correlationId = $handler->capturedCorrelationId();

        self::assertNotNull($correlationId);
        self::assertSame($response->getHeaderLine('Correlation-Id'), $correlationId->toString());
    }

    public function testCustomProviderWhenHeaderIsMissingThenItsIdentifierIsUsed(): void
    {
        /** @Given a fixed value the custom provider will return */
        $fixedValue = 'custom-fixed-id-999';

        /** @And a custom provider that returns that fixed correlation ID */
        $customProvider = new readonly class ($fixedValue) implements CorrelationIdProvider {
            public function __construct(private string $value)
            {
            }

            public function generate(): CorrelationId
            {
                return new OrderCorrelationId(value: $this->value);
            }
        };

        /** @And a middleware configured with the custom provider */
        $middleware = CorrelationIdMiddleware::build(provider: $customProvider);

        /** @And a request without the Correlation-Id header */
        $request = new ServerRequest('GET', '/');

        /** @And a handler that captures the request */
        $handler = new CapturingHandler();

        /** @When the middleware processes the request */
        $response = $middleware->process($request, $handler);

        /** @Then the custom provider value should be used */
        $correlationId = $handler->capturedCorrelationId();

        self::assertNotNull($correlationId);
        self::assertSame($fixedValue, $correlationId->toString());

        /** @And the response header should contain the custom value */
        self::assertSame($fixedValue, $response->getHeaderLine('Correlation-Id'));
    }

    public function testCorrelationIdWhenTwoRequestsWereHandledThenReadsTheLatest(): void
    {
        /** @Given a middleware using the default provider */
        $middleware = CorrelationIdMiddleware::build();

        /** @When the middleware processes two requests carrying different Correlation-Id headers */
        $middleware->process(
            new ServerRequest('GET', '/first', ['Correlation-Id' => 'req-first']),
            new CapturingHandler()
        );
        $middleware->process(
            new ServerRequest('GET', '/second', ['Correlation-Id' => 'req-second']),
            new CapturingHandler()
        );

        /** @Then the correlation ID of the request in flight should expose the latest value */
        self::assertSame('req-second', $middleware->correlationId()->toString());
    }

    #[DataProvider('requestOfTheClientDataProvider')]
    public function testRequestHeaderWhenTheHandlerRunsThenSameAsTheResponseHeader(ServerRequest $request): void
    {
        /** @Given the request of the data set */

        /** @And a handler that captures the request */
        $handler = new CapturingHandler();

        /** @When the middleware processes the request */
        $response = CorrelationIdMiddleware::build()->process($request, $handler);

        /** @Then the header that the handler receives has the identifier of the response */
        self::assertSame(
            $response->getHeaderLine('Correlation-Id'),
            $handler->capturedHeaderLine(name: 'Correlation-Id')
        );
    }

    public function testIdentifierWhenHeaderIsPaddedWithSpacesThenReusedWithoutThem(): void
    {
        /** @Given a request implementation that keeps the spaces around the Correlation-Id header */
        $request = new class ('GET', '/') extends ServerRequest {
            public function getHeaderLine(mixed $header): string
            {
                return '  req-abc-123  ';
            }
        };

        /** @When the middleware processes the request */
        $response = CorrelationIdMiddleware::build()->process($request, new CapturingHandler());

        /** @Then the correlation ID is reused without the spaces */
        self::assertSame('req-abc-123', $response->getHeaderLine('Correlation-Id'));
    }

    public function testCorrelationIdWhenARequestFollowsANestedOneThenReadsTheLatest(): void
    {
        /** @Given a middleware using the default provider */
        $middleware = CorrelationIdMiddleware::build();

        /** @And a request handled inside another one through that middleware */
        $middleware->process(new ServerRequest('GET', '/outer'), new NestingHandler(
            nested: new ServerRequest('GET', '/inner'),
            middleware: $middleware
        ));

        /** @When the middleware processes one more request */
        $middleware->process(
            new ServerRequest('GET', '/', ['Correlation-Id' => 'req-last']),
            new CapturingHandler()
        );

        /** @Then the identifier of that request is read */
        self::assertSame('req-last', $middleware->correlationId()->toString());
    }

    public function testCorrelationIdWhenTheFirstOfTwoInterleavedEndsThenReadsTheOther(): void
    {
        /** @Given a middleware using the default provider */
        $middleware = CorrelationIdMiddleware::build();

        /** @And a request whose handler suspends, in a fiber */
        $first = new Fiber(static fn(): ResponseInterface => $middleware->process(
            new ServerRequest('GET', '/', ['Correlation-Id' => 'req-first']),
            new SuspendingHandler()
        ));

        /** @And another one in a fiber of its own */
        $second = new Fiber(static fn(): ResponseInterface => $middleware->process(
            new ServerRequest('GET', '/', ['Correlation-Id' => 'req-second']),
            new SuspendingHandler()
        ));

        /** @And the first one is started and suspended */
        $first->start();

        /** @And the second one is started and suspended */
        $second->start();

        /** @When the first one ends */
        $first->resume();

        /** @Then the identifier of the one still running is read */
        self::assertSame('req-second', $middleware->correlationId()->toString());
    }

    public function testIdentifierWhenTwoMiddlewaresAreInThePipelineThenBothUseTheSame(): void
    {
        /** @Given an inner middleware with its own provider */
        $inner = CorrelationIdMiddleware::build(provider: new OrderCorrelationIdProvider(value: 'inner-1'));

        /** @And an outer middleware with another provider */
        $outer = CorrelationIdMiddleware::build(provider: new OrderCorrelationIdProvider(value: 'outer-1'));

        /** @And a handler that captures the request */
        $handler = new CapturingHandler();

        /** @When a request without the Correlation-Id header goes through both */
        $response = $outer->process(
            new ServerRequest('GET', '/'),
            new NextMiddleware(handler: $handler, middleware: $inner)
        );

        /** @Then the handler receives the identifier of the outer middleware */
        self::assertSame('outer-1', $handler->capturedCorrelationId()?->toString());

        /** @And the client receives the same one */
        self::assertSame('outer-1', $response->getHeaderLine('Correlation-Id'));
    }

    public function testCorrelationIdWhenARequestFollowsInterleavedOnesThenReadsTheLatest(): void
    {
        /** @Given a middleware using the default provider */
        $middleware = CorrelationIdMiddleware::build();

        /** @And a request whose handler suspends, in a fiber */
        $first = new Fiber(static fn(): ResponseInterface => $middleware->process(
            new ServerRequest('GET', '/', ['Correlation-Id' => 'req-first']),
            new SuspendingHandler()
        ));

        /** @And another one in a fiber of its own */
        $second = new Fiber(static fn(): ResponseInterface => $middleware->process(
            new ServerRequest('GET', '/', ['Correlation-Id' => 'req-second']),
            new SuspendingHandler()
        ));

        /** @And the first one is started and suspended */
        $first->start();

        /** @And the second one is started and suspended */
        $second->start();

        /** @And the first one ended */
        $first->resume();

        /** @And the second one ended after it */
        $second->resume();

        /** @When the middleware processes one more request */
        $middleware->process(
            new ServerRequest('GET', '/', ['Correlation-Id' => 'req-last']),
            new CapturingHandler()
        );

        /** @Then the identifier of that request is read */
        self::assertSame('req-last', $middleware->correlationId()->toString());
    }

    public function testCorrelationIdWhenTheHandlerFailsThenStillReadsTheRequestThatFailed(): void
    {
        /** @Given a middleware using the default provider */
        $middleware = CorrelationIdMiddleware::build();

        /** @And a handler that fails */
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willThrowException(new DomainException(message: 'Order is already paid.'));

        try {
            /** @When the middleware processes a request with a Correlation-Id header */
            $middleware->process(new ServerRequest('GET', '/', ['Correlation-Id' => 'req-failed']), $handler);
        } catch (DomainException) {
            /** @Then the identifier of that request is still read */
            self::assertSame('req-failed', $middleware->correlationId()->toString());
        }
    }

    public function testHeaderNameWhenReplacedThenACorrelationIdTakenBeforeReadsTheRequest(): void
    {
        /** @Given a middleware with the default header name */
        $middleware = CorrelationIdMiddleware::build();

        /** @And its correlation ID taken before the name is replaced */
        $correlationId = $middleware->correlationId();

        /** @When the copy with another header name processes a request */
        $middleware->withHeaderName(headerName: 'X-Request-ID')->process(
            new ServerRequest('GET', '/', ['X-Request-ID' => 'proxy-1']),
            new CapturingHandler()
        );

        /** @Then the correlation ID taken before reads the identifier of that request */
        self::assertSame('proxy-1', $correlationId->toString());
    }

    public function testHeaderNameWhenReplacedThenTheIdentifierIsReadFromItAndReturnedInIt(): void
    {
        /** @Given a middleware whose header is X-Request-ID */
        $middleware = CorrelationIdMiddleware::build()->withHeaderName(headerName: 'X-Request-ID');

        /** @And a request with that header and the default one */
        $request = new ServerRequest('GET', '/', ['X-Request-ID' => 'proxy-1', 'Correlation-Id' => 'client-1']);

        /** @When the middleware processes the request */
        $response = $middleware->process($request, new CapturingHandler());

        /** @Then the identifier of X-Request-ID is returned in that header */
        self::assertSame('proxy-1', $response->getHeaderLine('X-Request-ID'));

        /** @And the default header is not added to the response */
        self::assertFalse($response->hasHeader('Correlation-Id'));
    }

    public function testCustomProviderWhenItsIdentifierIsNotAHeaderValueThenTheHandlerDoesNotRun(): void
    {
        /** @Given a middleware whose provider returns an identifier with a line break */
        $middleware = CorrelationIdMiddleware::build(provider: new OrderCorrelationIdProvider(value: "9f1c\n"));

        /** @And a handler that captures the request */
        $handler = new CapturingHandler();

        try {
            /** @When the middleware processes a request without the Correlation-Id header */
            $middleware->process(new ServerRequest('GET', '/'), $handler);
        } catch (InvalidArgumentException) {
            /** @Then the handler did not run */
            self::assertFalse($handler->wasInvoked());
        }
    }

    public function testCorrelationIdWhenARequestIsHandledInsideAnotherThenTheOuterOneIsGivenBack(): void
    {
        /** @Given a middleware using the default provider */
        $middleware = CorrelationIdMiddleware::build();

        /** @And a handler that sends another request through the same middleware */
        $handler = new NestingHandler(
            nested: new ServerRequest('GET', '/inner', ['Correlation-Id' => 'inner']),
            middleware: $middleware
        );

        /** @When the middleware processes the outer request */
        $response = $middleware->process(new ServerRequest('GET', '/outer', ['Correlation-Id' => 'outer']), $handler);

        /** @Then the identifier of the outer request is read before and after the inner one */
        self::assertSame(['outer', 'inner', 'outer'], $response->getHeader('Identifiers'));

        /** @And after the outer request ended */
        self::assertSame('outer', $middleware->correlationId()->toString());
    }

    public static function invalidHeaderNamesDataProvider(): array
    {
        return [
            'Empty'                 => ['headerName' => ''],
            'Colon'                 => ['headerName' => 'X-Request-ID:'],
            'Not ASCII'             => ['headerName' => 'X-Requisição'],
            'Space inside'          => ['headerName' => 'X Request ID'],
            'Space before'          => ['headerName' => ' X-Request-ID'],
            'Line break at the end' => ['headerName' => "X-Request-ID\n"]
        ];
    }

    public static function requestOfTheClientDataProvider(): array
    {
        return [
            'Header missing'  => ['request' => new ServerRequest('GET', '/')],
            'Header reused'   => ['request' => new ServerRequest('GET', '/', ['Correlation-Id' => 'req-abc-123'])],
            'Header refused'  => ['request' => new ServerRequest('GET', '/', ['Correlation-Id' => 'bad id'])],
            'Header repeated' => ['request' => new ServerRequest('GET', '/', ['Correlation-Id' => ['abc', 'def']])]
        ];
    }

    public static function reusedCorrelationIdsDataProvider(): array
    {
        return [
            'UUID'                     => ['headerValue' => '0199c0de-7b1c-7f3a-9c55-2f6f0c1a4e77'],
            'ULID'                     => ['headerValue' => '01ARZ3NDEKTSV4RRFFQ69G5FAV'],
            'KSUID'                    => ['headerValue' => '0ujtsYcgvSTl8PAuAdqWYSMnLOv'],
            'URN'                      => ['headerValue' => 'urn:uuid:f47ac10b-58cc-4372-a567-0e02b2c3d479'],
            'Email like'               => ['headerValue' => 'job@worker~1'],
            'Dot and colon'            => ['headerValue' => 'orders.api:42'],
            'Base64 padded'            => ['headerValue' => 'q83vEjRWeJA+/w=='],
            'Snake case word'          => ['headerValue' => 'request_id_42'],
            'Single character'         => ['headerValue' => '0'],
            'Longest accepted'         => ['headerValue' => str_repeat('a', 255)],
            'AWS load balancer trace'  => [
                'headerValue' => 'Self=1-67891234-12456789abcdef0123456789;Root=1-67891233-abcdef012345678912345678'
            ],
            'W3C trace context parent' => [
                'headerValue' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01'
            ],
            'Hierarchical request id'  => [
                'headerValue' => '|9e74f0e5-efc4-41b5-86d1-3524a43bd891.bcec871c_1.#'
            ]
        ];
    }

    public static function refusedCorrelationIdsDataProvider(): array
    {
        return [
            'Quote'             => ['headerValue' => 'abc"def'],
            'Percent sign'      => ['headerValue' => 'abc%0adef'],
            'Inner tab'         => ['headerValue' => "abc\tdef"],
            'Inner space'       => ['headerValue' => 'abc level=INFO'],
            'Invalid UTF-8'     => ['headerValue' => "abc\xFF"],
            'Valid UTF-8'       => ['headerValue' => 'pedido-é'],
            'Curly braces'      => ['headerValue' => '${abc}'],
            'Markup at start'   => ['headerValue' => '<b>abc'],
            'Longer than 255'   => ['headerValue' => str_repeat('a', 256)],
            'Repeated header'   => ['headerValue' => 'abc, def'],
            'Comma without gap' => ['headerValue' => 'abc,def']
        ];
    }
}
