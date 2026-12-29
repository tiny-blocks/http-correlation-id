<?php

declare(strict_types=1);

namespace TinyBlocks\Http\CorrelationId;

use TinyBlocks\Http\CorrelationId\Exceptions\CorrelationIdIsInvalid;

/**
 * Correlation identifier read from a text, such as the one of a message that a worker consumes.
 *
 * <p>The text has at most 255 characters, each one a letter, a digit, or one of
 * <code>- _ . : ; / + = @ | # ~</code>, as the identifier of an inbound request.</p>
 */
final readonly class TextCorrelationId implements CorrelationId
{
    private const string SHAPE = '/^[A-Za-z0-9_.:;\/+=@|#~\-]{1,255}$/D';

    private function __construct(private string $value)
    {
    }

    /**
     * Creates a TextCorrelationId from the text of an identifier.
     *
     * @param string $value The text of the identifier.
     * @return TextCorrelationId The created instance.
     * @throws CorrelationIdIsInvalid If the text is empty, is too long, or has any other character.
     */
    public static function from(string $value): TextCorrelationId
    {
        return (TextCorrelationId::tryFrom(value: $value) ?? throw new CorrelationIdIsInvalid());
    }

    /**
     * Creates a TextCorrelationId from the text of an identifier, or returns null when the text is not valid.
     *
     * @param string $value The text of the identifier.
     * @return TextCorrelationId|null The created instance, or null when the text is not a valid identifier.
     */
    public static function tryFrom(string $value): ?TextCorrelationId
    {
        return preg_match(self::SHAPE, $value) === 1 ? new TextCorrelationId(value: $value) : null;
    }

    public function toString(): string
    {
        return $this->value;
    }
}
