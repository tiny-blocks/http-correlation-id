# Http Correlation Id

[![License](https://img.shields.io/badge/license-MIT-green)](https://github.com/tiny-blocks/http-correlation-id/blob/main/LICENSE)

* [Overview](#overview)
* [Installation](#installation)
* [How to use](#how-to-use)
    + [Adding the middleware](#adding-the-middleware)
    + [Reusing an inbound identifier](#reusing-an-inbound-identifier)
    + [Reading the identifier](#reading-the-identifier)
    + [Correlating logs](#correlating-logs)
    + [Propagating to outbound requests](#propagating-to-outbound-requests)
    + [Generating your own identifiers](#generating-your-own-identifiers)
* [FAQ](#faq)
* [License](#license)
* [Contributing](#contributing)

## Overview

A PSR-15 middleware that gives every HTTP request a correlation identifier, so one request can be followed through logs
and across services. It reuses the identifier of the inbound `Correlation-Id` header, or generates a UUID v7 when there
is none, and returns it in the `Correlation-Id` header of the response.

The library also ships a PSR-3 logger decorator that adds the identifier to every log entry. It does not send HTTP
requests. To carry the identifier to other services, use it with a PSR-18 client, such as the one of
[tiny-blocks/http](https://github.com/tiny-blocks/http).

## Installation

```bash
composer require tiny-blocks/http-correlation-id
```

## How to use

The examples use the messages of `guzzlehttp/psr7`. Any PSR-7 implementation works.

### Adding the middleware

Build the middleware and add it to the pipeline of your framework, before the middlewares and handlers that need the
identifier. This example calls it directly, as a framework does.

```php
<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TinyBlocks\Http\CorrelationId\CorrelationIdMiddleware;

$handler = new class () implements RequestHandlerInterface {
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new Response();
    }
};

$middleware = CorrelationIdMiddleware::build();

$response = $middleware->process(new ServerRequest('GET', '/orders'), $handler);

echo $response->getHeaderLine('Correlation-Id'); # 0199c0de-7b1c-7f3a-9c55-2f6f0c1a4e77, a new UUID v7
```

### Reusing an inbound identifier

The client chooses the value of the header, and that value reaches logs, outbound requests, and the response. It is
reused only when it follows both rules. Spaces around the value are ignored.

| Rule       | Accepted                                                                     |
|------------|------------------------------------------------------------------------------|
| Length     | From 1 to 255 characters.                                                    |
| Characters | ASCII letters, digits, and `-` `_` `.` `:` `;` `/` `+` `=` `@` `\|` `#` `~`. |

UUID, ULID, Base64, W3C `traceparent`, and AWS trace identifiers all follow them. Any other value is replaced by a
generated identifier. The request is never refused and no exception is raised. A repeated header is replaced too,
because its values are joined by a comma, which is not accepted.

### Reading the identifier

There are two ways to read the identifier of the current request, both as a `CorrelationId`:

| Where                                                       | Use it                                                 |
|-------------------------------------------------------------|--------------------------------------------------------|
| Request attribute `CorrelationIdMiddleware::ATTRIBUTE_NAME` | In a handler or middleware that has the request.       |
| `$middleware->correlationId()`                              | In a service without the request. Inject it only once. |

```php
<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TinyBlocks\Http\CorrelationId\CorrelationIdMiddleware;

$handler = new class () implements RequestHandlerInterface {
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $correlationId = $request->getAttribute(CorrelationIdMiddleware::ATTRIBUTE_NAME);

        return new Response(200, [], $correlationId->toString());
    }
};

$middleware = CorrelationIdMiddleware::build();
$correlationId = $middleware->correlationId();

echo $correlationId->toString(); # An empty string, because no request was handled yet.

$request = new ServerRequest('GET', '/orders', [CorrelationIdMiddleware::HEADER_NAME => 'req-abc-123']);

echo $middleware->process($request, $handler)->getBody(); # req-abc-123
echo $correlationId->toString();                          # req-abc-123
```

`correlationId()` always returns the same instance, and `toString()` reads the identifier of the last request the
middleware received. See the [FAQ](#faq) before using it in a runtime that handles several requests at the same time.

### Correlating logs

`CorrelatedLogger` decorates any PSR-3 logger and adds the identifier to the context of every entry, under the
`correlation_id` key. Decorate the logger once and inject the result everywhere.

```php
<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use TinyBlocks\Http\CorrelationId\CorrelatedLogger;
use TinyBlocks\Http\CorrelationId\CorrelationIdMiddleware;

# Stands for the logger of your application.
$applicationLogger = new class () extends AbstractLogger {
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        echo $message, ' ', json_encode($context), PHP_EOL;
    }
};

$middleware = CorrelationIdMiddleware::build();
$logger = CorrelatedLogger::from(logger: $applicationLogger, correlationId: $middleware->correlationId());

$handler = new readonly class ($logger) implements RequestHandlerInterface {
    public function __construct(private LoggerInterface $logger)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->logger->info('Order placed.', ['order_id' => 42]);

        return new Response(201);
    }
};

$middleware->process(new ServerRequest('POST', '/orders', ['Correlation-Id' => 'req-abc-123']), $handler);

# Order placed. {"order_id":42,"correlation_id":"req-abc-123"}
```

An entry written before the first request has no `correlation_id`. In a long-running process, an entry written between
two requests carries the identifier of the last one.

### Propagating to outbound requests

Set the `CorrelationIdMiddleware::HEADER_NAME` header on every request sent to another service. With
[tiny-blocks/http](https://github.com/tiny-blocks/http), `TinyBlocks\Http\Client\HeaderSettingClient` decorates any
PSR-18 client and reads the value each time a request is sent. Before the first request the value is empty and the
header is not added.

```php
$client = HeaderSettingClient::with(client: $psr18Client, headerValues: [
    CorrelationIdMiddleware::HEADER_NAME => static fn(): string => $correlationId->toString()
]);
```

### Generating your own identifiers

Implement `CorrelationIdProvider` to replace UUID v7. It is called only when the request has no identifier to reuse.

```php
<?php

declare(strict_types=1);

use TinyBlocks\Http\CorrelationId\CorrelationId;
use TinyBlocks\Http\CorrelationId\CorrelationIdMiddleware;
use TinyBlocks\Http\CorrelationId\CorrelationIdProvider;

final readonly class OrderCorrelationId implements CorrelationId
{
    public function __construct(private string $value)
    {
    }

    public function toString(): string
    {
        return $this->value;
    }
}

final readonly class OrderCorrelationIdProvider implements CorrelationIdProvider
{
    public function generate(): CorrelationId
    {
        return new OrderCorrelationId(value: sprintf('orders-%s', bin2hex(random_bytes(8))));
    }
}

# A request without an identifier gets one such as orders-9f86d081884c7d65.
$middleware = CorrelationIdMiddleware::build(provider: new OrderCorrelationIdProvider());
```

## FAQ

### 01. Is `correlationId()` safe when one process handles several requests at the same time?

No. The middleware instance holds one identifier, so requests handled at the same time in one process, as with Swoole
coroutines, overwrite each other. Read the request attribute there, because it belongs to the request. In PHP-FPM, and
in workers that handle one request at a time, `correlationId()` and `CorrelatedLogger` are safe.

## License

**Http Correlation Id** is licensed under [MIT](LICENSE).

## Contributing

Please follow the [contributing guidelines](https://github.com/tiny-blocks/.github/blob/main/CONTRIBUTING.md) to
contribute to the project.
