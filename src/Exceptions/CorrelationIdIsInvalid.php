<?php

declare(strict_types=1);

namespace TinyBlocks\Http\CorrelationId\Exceptions;

use InvalidArgumentException;

/**
 * Raised when a text is not a valid correlation identifier. The message never has the text.
 */
final class CorrelationIdIsInvalid extends InvalidArgumentException
{
    private const string REASON = 'A correlation ID must have 1 to 255 characters, each one a letter, a digit, '
        . 'or one of - _ . : ; / + = @ | # ~.';

    public function __construct()
    {
        parent::__construct(message: self::REASON);
    }
}
