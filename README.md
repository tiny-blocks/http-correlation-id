# Http Correlation Id

[![License](https://img.shields.io/badge/license-MIT-green)](https://github.com/tiny-blocks/http-correlation-id/blob/main/LICENSE)

* [Overview](#overview)
* [Installation](#installation)
* [How to use](#how-to-use)
    + [Registering](#registering)
        - [Pipeline order](#pipeline-order)
    + [Configuring](#configuring)
        - [Custom provider](#custom-provider)
        - [withHeaderName](#withheadername)
    + [Identifying](#identifying)
        - [Reused identifiers](#reused-identifiers)
        - [Generated identifiers](#generated-identifiers)
    + [Reading](#reading)
        - [Request attribute](#request-attribute)
        - [correlationId](#correlationid)
        - [TextCorrelationId](#textcorrelationid)
    + [Logging](#logging)
        - [CorrelatedLogger](#correlatedlogger)
    + [Propagating](#propagating)
        - [HTTP requests](#http-requests)
        - [Messages](#messages)
* [FAQ](#faq)
* [License](#license)
* [Contributing](#contributing)

## Overview

A PSR-15 middleware that gives every HTTP request a correlation identifier, so one request can be followed through logs
and across services. It reuses the identifier of the inbound `Correlation-Id` header, or generates one when there is
none, and returns it in the response.

A PSR-3 logger decorator that adds the identifier to every log entry comes with it. The library does not send HTTP
requests. To carry the identifier to other services, use it with a PSR-18 client, such as the one of
[tiny-blocks/http](https://github.com/tiny-blocks/http).

Documentation: [tiny-blocks.github.io/http-correlation-id](https://tiny-blocks.github.io/http-correlation-id/)

## Installation

```bash
composer require tiny-blocks/http-correlation-id
```

## How to use

Build `CorrelationIdMiddleware` and add it to the pipeline of your framework. This example calls it directly, as a
framework does.

```php
<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TinyBlocks\Http\CorrelationId\CorrelationIdMiddleware;

$handler = new class implements RequestHandlerInterface {
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $correlationId = $request->getAttribute(CorrelationIdMiddleware::ATTRIBUTE_NAME);

        return new Response(200, [], sprintf('Handled %s.', $correlationId->toString()));
    }
};

$middleware = CorrelationIdMiddleware::build();
$request = new ServerRequest('GET', '/orders', ['Correlation-Id' => 'req-abc-123']);
$response = $middleware->process($request, $handler);

echo $response->getHeaderLine('Correlation-Id'); # req-abc-123
echo $response->getBody();                       # Handled req-abc-123.
```

The examples use the messages of `guzzlehttp/psr7`. Any PSR-7 implementation works. The short examples below use the
same imports and variables.

### Registering

#### Pipeline order

Register the middleware so that it runs before every middleware and handler that needs the identifier, the ones that
log and handle errors included. In Slim, the last middleware added runs first:

```php
$application->add($errorMiddleware);
$application->add($logMiddleware);
$application->add($correlationIdMiddleware); # Runs first.
```

Create it once and share the instance, because [correlationId](#correlationid) and the logs read the identifier from
the instance that handles the request.

### Configuring

#### Custom provider

`build` takes a `CorrelationIdProvider`, which generates the identifiers in place of UUID v7. It is called only when the
request has no identifier to reuse. The value must be valid as a header, so without line breaks or control characters.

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

#### withHeaderName

Returns a copy that uses another header in place of `Correlation-Id`, in requests and in responses. Use it behind a
proxy that already identifies every request.

```php
$behindProxy = CorrelationIdMiddleware::build()->withHeaderName(headerName: 'X-Request-ID');
$response = $behindProxy->process(new ServerRequest('GET', '/orders', ['X-Request-ID' => 'proxy-42']), $handler);
echo $response->getHeaderLine('X-Request-ID'); # proxy-42
```

Raises `TinyBlocks\Http\CorrelationId\Exceptions\HeaderNameIsInvalid` when the name is not a token of RFC 9110.

### Identifying

Every request ends up with one identifier, reused or generated. It is in the `Correlation-Id` header of the request that
the handler receives and of the response.

#### Reused identifiers

The client chooses the value of the header, and that value reaches logs, outbound requests, and the response. It is
reused only when it follows both rules. Spaces around the value are ignored.

| Rule       | Accepted                                                                     |
|------------|------------------------------------------------------------------------------|
| Length     | From 1 to 255 characters.                                                    |
| Characters | ASCII letters, digits, and `-` `_` `.` `:` `;` `/` `+` `=` `@` `\|` `#` `~`. |

The identifiers in common use follow them:

| Identifier              | Example                                                   |
|-------------------------|-----------------------------------------------------------|
| UUID                    | `0199c0de-7b1c-7f3a-9c55-2f6f0c1a4e77`                    |
| ULID                    | `01ARZ3NDEKTSV4RRFFQ69G5FAV`                              |
| Base64                  | `q83vEjRWeJA+/w==`                                        |
| W3C `traceparent`       | `00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01` |
| AWS load balancer trace | `Root=1-67891233-abcdef012345678912345678`                |
| Hierarchical request id | `\|9e74f0e5-efc4-41b5-86d1-3524a43bd891.bcec871c_1.`      |
| Name and number         | `orders.api:42`                                           |

Any other value is replaced by a generated identifier. The request is never refused and no exception is raised. A
repeated header is replaced too, because its values arrive joined by a comma, which is not accepted.

#### Generated identifiers

A request without an identifier to reuse gets a UUID v7, or the one of your [provider](#custom-provider).

```php
$middleware->process(new ServerRequest('GET', '/orders'), $handler)->getHeaderLine('Correlation-Id');
# 0199c0de-7b1c-7f3a-9c55-2f6f0c1a4e77
```

### Reading

The identifier is a `CorrelationId`, and `toString()` returns its text.

#### Request attribute

Use the attribute `CorrelationIdMiddleware::ATTRIBUTE_NAME` in a handler or middleware, which has the request, as in the
[main example](#how-to-use).

#### correlationId

Use it in a service that does not have the request, such as an HTTP client or a message publisher. It always returns the
same instance, so inject it only once. `toString()` reads the identifier of the request being handled. Between two
requests it reads the last one, and before the first request an empty text.

```php
$correlationId = CorrelationIdMiddleware::build()->correlationId();
$correlationId->toString(); # An empty text, because no request was handled yet.
```

**Do not use it when one process handles several requests at the same time.** See the [FAQ](#faq).

#### TextCorrelationId

Creates a `CorrelationId` from a text, where there is no request, as in a worker, a console command, or a test. It
accepts the same characters as a [reused identifier](#reused-identifiers).

```php
<?php

declare(strict_types=1);

use TinyBlocks\Http\CorrelationId\TextCorrelationId;

TextCorrelationId::from(value: 'req-abc-123')->toString(); # req-abc-123
TextCorrelationId::tryFrom(value: 'two words');            # null
```

`from` raises `TinyBlocks\Http\CorrelationId\Exceptions\CorrelationIdIsInvalid` for any other text, without the text in
the message.

### Logging

#### CorrelatedLogger

Decorates any PSR-3 logger, and adds the identifier to the context of every entry, under the `correlation_id` key.
Decorate the logger once and inject the result everywhere.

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
$applicationLogger = new class extends AbstractLogger {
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

### Propagating

#### HTTP requests

Set the `CorrelationIdMiddleware::HEADER_NAME` header, or the one of [withHeaderName](#withheadername), on every request
sent to another service. `TinyBlocks\Http\Client\HeaderSettingClient` of
[tiny-blocks/http](https://github.com/tiny-blocks/http) decorates any PSR-18 client, and reads the value each time a
request is sent. While the value is empty, it does not add the header.

```php
$client = HeaderSettingClient::with(client: $psr18Client, headerValues: [
    CorrelationIdMiddleware::HEADER_NAME => static fn(): string => $correlationId->toString()
]);
```

#### Messages

Write the identifier in the message when you publish it, so its consumer can log with the same one.

```php
$message = ['order_id' => 42, 'correlation_id' => $middleware->correlationId()->toString()];
```

The consumer creates the identifier with [TextCorrelationId](#textcorrelationid), and a
[CorrelatedLogger](#correlatedlogger) for that message:

```php
$consumed = TextCorrelationId::from(value: $message['correlation_id']);
$consumerLogger = CorrelatedLogger::from(logger: $applicationLogger, correlationId: $consumed);
$consumerLogger->info('Order shipped.'); # Order shipped. {"correlation_id":"req-abc-123"}
```

Use `tryFrom` when a message without a valid identifier must still be handled.

## FAQ

### 01. Should the identifier be read from the request or from `correlationId()`?

From the request where there is one, because the attribute belongs to that request alone. `correlationId()` belongs to
the middleware instance, which holds one identifier.

| Runtime                                                          | `correlationId()` and `CorrelatedLogger`      |
|------------------------------------------------------------------|-----------------------------------------------|
| PHP-FPM, Apache, and workers that handle one request at a time   | Safe.                                         |
| Several requests at the same time in one process, as with Swoole | Not safe. The requests overwrite one another. |

## License

**Http Correlation Id** is licensed under [MIT](LICENSE).

## Contributing

Please follow the [contributing guidelines](https://github.com/tiny-blocks/.github/blob/main/CONTRIBUTING.md) to
contribute to the project.
