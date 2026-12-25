<?php

declare(strict_types=1);

namespace Maviance\Smobilpay\Tests\Unit\Http;

use Maviance\Smobilpay\Exception\SmobilpayParseException;
use Maviance\Smobilpay\Http\LenientDateParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LenientDateParserTest extends TestCase
{
    public function testNullReturnsNull(): void
    {
        self::assertNull(LenientDateParser::parse(null));
    }

    public function testEmptyStringReturnsNull(): void
    {
        self::assertNull(LenientDateParser::parse(''));
        self::assertNull(LenientDateParser::parse('   '));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function acceptedFormats(): array
    {
        return [
            'iso date only'           => ['2025-11-05',                       '2025-11-05T00:00:00.000000+00:00'],
            'iso offset datetime'     => ['2025-11-05T00:00:00+01:00',        '2025-11-05T00:00:00.000000+01:00'],
            'iso offset datetime utc' => ['2025-11-05T12:34:56+00:00',        '2025-11-05T12:34:56.000000+00:00'],
            'iso zoned z'             => ['2025-11-05T12:34:56Z',             '2025-11-05T12:34:56.000000+00:00'],
            'iso local datetime'      => ['2025-11-05T12:34:56',              '2025-11-05T12:34:56.000000+00:00'],
            'space separator'         => ['2025-11-05 12:34:56',              '2025-11-05T12:34:56.000000+00:00'],
            'fractional seconds z'    => ['2025-11-05T12:34:56.789012Z',      '2025-11-05T12:34:56.789012+00:00'],
            'fractional seconds offset' => ['2025-11-05T12:34:56.500000+01:00', '2025-11-05T12:34:56.500000+01:00'],
            'trailing whitespace'     => ['  2025-11-05  ',                   '2025-11-05T00:00:00.000000+00:00'],
            'leap day'                => ['2028-02-29',                       '2028-02-29T00:00:00.000000+00:00'],
        ];
    }

    #[DataProvider('acceptedFormats')]
    public function testAcceptsKnownFormats(string $input, string $expected): void
    {
        $result = LenientDateParser::parse($input);
        self::assertNotNull($result);
        self::assertSame($expected, $result->format('Y-m-d\TH:i:s.uP'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function impossibleDates(): array
    {
        return [
            'february 30'          => ['2026-02-30'],
            'february 29 outside a leap year' => ['2026-02-29'],
            'month 13'             => ['2026-13-01'],
            'datetime with offset' => ['2026-02-30T10:00:00+01:00'],
            'datetime with space'  => ['2026-02-30 10:00:00'],
            'nul byte'             => ["2026-02-28\0T10:00:00Z"],
        ];
    }

    #[DataProvider('impossibleDates')]
    public function testImpossibleDateThrows(string $input): void
    {
        $this->expectException(SmobilpayParseException::class);
        LenientDateParser::parse($input);
    }

    public function testJunkThrows(): void
    {
        $this->expectException(SmobilpayParseException::class);
        LenientDateParser::parse('not-a-date');
    }
}
