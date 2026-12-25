<?php

declare(strict_types=1);

namespace Maviance\Smobilpay\Tests\Unit\Http;

use Maviance\Smobilpay\Exception\SmobilpayParseException;
use Maviance\Smobilpay\Http\JsonSerializer;
use Maviance\Smobilpay\Model\ApiError;
use Maviance\Smobilpay\Model\Merchant;
use Maviance\Smobilpay\Model\PaymentStatus;
use Maviance\Smobilpay\Model\QuoteResponse;
use Maviance\Smobilpay\Model\Service;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

final class JsonSerializerEdgeCasesTest extends TestCase
{
    private function s(): JsonSerializer
    {
        return new JsonSerializer();
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function service(array $overrides): string
    {
        return (string) json_encode($overrides + [
            'serviceid' => 1, 'merchant' => 'ENEO', 'title' => 't',
            'country' => 'CMR', 'localCur' => 'XAF',
            'type' => 'CASHOUT', 'status' => 'Active',
        ]);
    }

    public function testDecodePrimitiveTrue(): void
    {
        self::assertTrue($this->s()->decodePrimitive('true'));
    }

    public function testDecodePrimitiveFalse(): void
    {
        self::assertFalse($this->s()->decodePrimitive('false'));
    }

    public function testDecodePrimitiveNumber(): void
    {
        self::assertSame(42, $this->s()->decodePrimitive('42'));
    }

    public function testDecodePrimitiveEmptyThrows(): void
    {
        $this->expectException(SmobilpayParseException::class);
        $this->s()->decodePrimitive('');
    }

    public function testDecodePrimitiveMalformedThrows(): void
    {
        $this->expectException(SmobilpayParseException::class);
        $this->s()->decodePrimitive('{broken');
    }

    public function testDecodeListWithNonArrayBodyThrows(): void
    {
        $this->expectException(SmobilpayParseException::class);
        $this->s()->decode('{"not": "an array"}', [Merchant::class]);
    }

    public function testDecodeListWithNonObjectElementThrows(): void
    {
        $this->expectException(SmobilpayParseException::class);
        $this->s()->decode('["string-not-object"]', [Merchant::class]);
    }

    public function testDecodeObjectAsArrayShorthandRejects(): void
    {
        // The shorthand [class] only works for JSON arrays.
        $this->expectException(SmobilpayParseException::class);
        $this->s()->decode('"plain-string"', ApiError::class);
    }

    public function testDecodeEmptyObjectAsListThrows(): void
    {
        $this->expectException(SmobilpayParseException::class);
        $this->s()->decode('{}', [Merchant::class]);
    }

    /**
     * @return array<string, array{mixed, bool}>
     */
    public static function booleans(): array
    {
        return [
            'true'           => [true, true],
            'false'          => [false, false],
            'string "true"'  => ['true', true],
            'string "false"' => ['false', false],
            'number 1'       => [1, true],
            'number 0'       => [0, false],
            'string "1"'     => ['1', true],
            'string "0"'     => ['0', false],
        ];
    }

    #[DataProvider('booleans')]
    public function testDecodeBoolean(mixed $wire, bool $expected): void
    {
        $service = $this->s()->decode($this->service(['isVerifiable' => $wire]), Service::class);
        self::assertInstanceOf(Service::class, $service);
        self::assertSame($expected, $service->isVerifiable);
    }

    public function testDecodeNumericStrings(): void
    {
        $service = $this->s()->decode($this->service(['serviceid' => '4321', 'denomination' => '100.00']), Service::class);
        self::assertInstanceOf(Service::class, $service);
        self::assertSame(4321, $service->serviceid);
        self::assertSame(100, $service->denomination);
    }

    /**
     * @return array<string, array{class-string, array<string, mixed>}>
     */
    public static function wrongTypes(): array
    {
        return [
            'int from text'              => [Service::class, ['serviceid' => 'abc']],
            'int from text with digits'  => [Service::class, ['serviceid' => '12abc']],
            'int from empty string'      => [Service::class, ['serviceid' => '']],
            'int from fraction'          => [Service::class, ['serviceid' => 12.5]],
            'int from fraction string'   => [Service::class, ['serviceid' => '12.5']],
            'int out of range'           => [Service::class, ['serviceid' => '1e30']],
            'int from boolean'           => [Service::class, ['serviceid' => true]],
            'int from list'              => [Service::class, ['serviceid' => [1]]],
            'bool from other text'       => [Service::class, ['isVerifiable' => 'no']],
            'bool from other number'     => [Service::class, ['isVerifiable' => 2]],
            'string from list'           => [Service::class, ['merchant' => ['ENEO']]],
            'string from object'         => [Service::class, ['merchant' => ['code' => 'ENEO']]],
            'enum from list'             => [Service::class, ['type' => ['CASHOUT']]],
            'enum from number'           => [Service::class, ['type' => 1]],
            'nested list from object'    => [Service::class, ['hint' => ['a' => ['language' => 'en']]]],
            'nested list from {}'        => [Service::class, ['hint' => new stdClass()]],
            'float from text'            => [PaymentStatus::class, ['priceLocalCur' => 'abc']],
            'float from text with digits' => [PaymentStatus::class, ['priceLocalCur' => '1,234.00']],
            'nested object from text'    => [PaymentStatus::class, ['commission' => 'none']],
            'nested object from number'  => [PaymentStatus::class, ['commission' => 5]],
            'malformed uuid'             => [QuoteResponse::class, ['quoteId' => 'not-a-uuid']],
        ];
    }

    /**
     * @param class-string $class
     * @param array<string, mixed> $overrides
     */
    #[DataProvider('wrongTypes')]
    public function testDecodeWrongTypeThrowsParseException(string $class, array $overrides): void
    {
        $json = match ($class) {
            Service::class => $this->service($overrides),
            PaymentStatus::class => (string) json_encode($overrides + [
                'ptn' => 'PTN-1', 'timestamp' => '2026-05-02T08:34:12+00:00', 'status' => 'SUCCESS',
            ]),
            default => (string) json_encode($overrides + [
                'expiresAt' => '2026-05-02T08:35:00+00:00', 'payItemId' => 'PI-X',
            ]),
        };
        $this->expectException(SmobilpayParseException::class);
        $this->s()->decode($json, $class);
    }

    public function testHydrateStdClass(): void
    {
        /** @var stdClass $obj */
        $obj = $this->s()->decode('{"foo":1,"bar":"x"}', stdClass::class);
        self::assertSame(1, $obj->foo);
        self::assertSame('x', $obj->bar);
    }

    public function testEncodeArrayValueWithNestedNulls(): void
    {
        // Use a fresh anonymous object whose property is an array containing
        // null values — encoder should strip them.
        $obj = new class () {
            /** @var array<string, mixed> */
            public readonly array $items;

            public function __construct()
            {
                $this->items = ['a' => 1, 'b' => null, 'c' => 3];
            }
        };
        $json = $this->s()->encode($obj);
        self::assertSame('{"items":{"a":1,"c":3}}', $json);
    }
}
