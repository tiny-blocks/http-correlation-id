<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Http\CorrelationId\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TinyBlocks\Http\CorrelationId\CorrelatedLogger;
use TinyBlocks\Http\CorrelationId\Exceptions\CorrelationIdIsInvalid;
use TinyBlocks\Http\CorrelationId\TextCorrelationId;

final class TextCorrelationIdTest extends TestCase
{
    #[DataProvider('acceptedTextsDataProvider')]
    public function testFromWhenTextIsAcceptedThenKeepsIt(string $value): void
    {
        /** @When creating the identifier from the text */
        $correlationId = TextCorrelationId::from(value: $value);

        /** @Then it has the same text */
        self::assertSame($value, $correlationId->toString());
    }

    #[DataProvider('refusedTextsDataProvider')]
    public function testTryFromWhenTextIsRefusedThenIsNull(string $value): void
    {
        /** @When creating the identifier from the text */
        $correlationId = TextCorrelationId::tryFrom(value: $value);

        /** @Then there is no identifier */
        self::assertNull($correlationId);
    }

    #[DataProvider('acceptedTextsDataProvider')]
    public function testTryFromWhenTextIsAcceptedThenKeepsIt(string $value): void
    {
        /** @When creating the identifier from the text */
        $correlationId = TextCorrelationId::tryFrom(value: $value);

        /** @Then it has the same text */
        self::assertSame($value, $correlationId?->toString());
    }

    #[DataProvider('refusedTextsDataProvider')]
    public function testFromWhenTextIsRefusedThenTheMessageOmitsIt(string $value): void
    {
        /** @Then the message has only what is accepted */
        $this->expectException(CorrelationIdIsInvalid::class);
        $this->expectExceptionMessageMatches(
            '/^A correlation ID must have 1 to 255 characters, each one a letter, a digit, or one of [^\n\0]+\.$/D'
        );

        /** @When creating the identifier from the text */
        TextCorrelationId::from(value: $value);
    }

    public function testEntryWhenAMessageIsConsumedThenItsContextHasTheIdentifier(): void
    {
        /** @Given an in-memory PSR-3 logger */
        $logger = new CapturingLogger();

        /** @And a correlated logger over the identifier of a message */
        $correlatedLogger = CorrelatedLogger::from(
            logger: $logger,
            correlationId: TextCorrelationId::from(value: 'req-abc-123')
        );

        /** @When a log entry is emitted while the message is handled */
        $correlatedLogger->info('Order shipped.', ['order_id' => 42]);

        /** @Then the recorded entry has the identifier of the message */
        self::assertSame(
            [
                [
                    'level'   => 'info',
                    'message' => 'Order shipped.',
                    'context' => ['order_id' => 42, 'correlation_id' => 'req-abc-123']
                ]
            ],
            $logger->loggedEntries()
        );
    }

    /**
     * @return array<string, array<string, string>>
     */
    public static function refusedTextsDataProvider(): array
    {
        return [
            'Empty'                  => ['value' => ''],
            'Space around it'        => ['value' => ' req-abc-123'],
            'Line break at the end'  => ['value' => "req-abc-123\n"],
            'Line break in it'       => ['value' => "req-abc-123\nadmin logged in"],
            'NUL character'          => ['value' => "req\0abc"],
            'Accented letter'        => ['value' => 'requisição'],
            'More than 255 letters'  => ['value' => str_repeat('a', 256)],
            'Two values of a header' => ['value' => 'req-abc-123, req-def-456']
        ];
    }

    /**
     * @return array<string, array<string, string>>
     */
    public static function acceptedTextsDataProvider(): array
    {
        return [
            'Digit zero'        => ['value' => '0'],
            'UUID'              => ['value' => '0199c0de-7b1c-7f3a-9c55-2f6f0c1a4e77'],
            'Every symbol'      => ['value' => '-_.:;/+=@|#~'],
            'Exactly 255 of it' => ['value' => str_repeat('a', 255)]
        ];
    }
}
