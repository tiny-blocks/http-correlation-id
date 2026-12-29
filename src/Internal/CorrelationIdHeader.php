<?php

declare(strict_types=1);

namespace TinyBlocks\Http\CorrelationId\Internal;

use Psr\Http\Message\MessageInterface;
use Psr\Http\Message\ServerRequestInterface;
use TinyBlocks\Http\CorrelationId\CorrelationId;
use TinyBlocks\Http\CorrelationId\Exceptions\HeaderNameIsInvalid;
use TinyBlocks\Http\CorrelationId\TextCorrelationId;

final readonly class CorrelationIdHeader
{
    private const string TOKEN = '/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/D';

    private function __construct(private string $name)
    {
    }

    public static function named(string $name): CorrelationIdHeader
    {
        if (preg_match(self::TOKEN, $name) !== 1) {
            $template = 'Header name must be a token of RFC 9110, got <%s>.';

            throw new HeaderNameIsInvalid(message: sprintf($template, $name));
        }

        return new CorrelationIdHeader(name: $name);
    }

    public function readFrom(ServerRequestInterface $request): ?TextCorrelationId
    {
        return TextCorrelationId::tryFrom(value: trim($request->getHeaderLine($this->name)));
    }

    /**
     * @template TMessage of MessageInterface
     * @param TMessage $message
     * @return TMessage
     */
    public function writtenTo(MessageInterface $message, CorrelationId $correlationId): MessageInterface
    {
        return $message->withHeader($this->name, $correlationId->toString());
    }
}
