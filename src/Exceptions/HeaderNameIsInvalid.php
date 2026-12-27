<?php

declare(strict_types=1);

namespace TinyBlocks\Http\CorrelationId\Exceptions;

use InvalidArgumentException;

/**
 * Raised when the name given for the correlation header is not a token of RFC 9110.
 */
final class HeaderNameIsInvalid extends InvalidArgumentException
{
}
