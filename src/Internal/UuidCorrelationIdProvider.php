<?php

declare(strict_types=1);

namespace TinyBlocks\Http\CorrelationId\Internal;

use Ramsey\Uuid\Generator\RandomBytesGenerator;
use Ramsey\Uuid\Generator\UnixTimeGenerator;
use TinyBlocks\Http\CorrelationId\CorrelationId;
use TinyBlocks\Http\CorrelationId\CorrelationIdProvider;

final readonly class UuidCorrelationIdProvider implements CorrelationIdProvider
{
    private const string TEMPLATE = '%s%s-%s-%s-%s-%s%s%s';
    private const string PAYLOAD_BITS = "\xff\xff\xff\xff\xff\xff\x0f\xff\x3f\xff\xff\xff\xff\xff\xff\xff";
    private const string VERSION_AND_VARIANT = "\x00\x00\x00\x00\x00\x00\x70\x00\x80\x00\x00\x00\x00\x00\x00\x00";

    public function generate(): CorrelationId
    {
        $bytes = new UnixTimeGenerator(randomGenerator: new RandomBytesGenerator())->generate();
        $groups = str_split(bin2hex(($bytes & self::PAYLOAD_BITS) | self::VERSION_AND_VARIANT), 4);

        return ResolvedCorrelationId::from(value: vsprintf(self::TEMPLATE, $groups));
    }
}
