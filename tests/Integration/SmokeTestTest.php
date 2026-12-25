<?php

declare(strict_types=1);

namespace Maviance\Smobilpay\Tests\Integration;

use Maviance\Smobilpay\Samples\SmokeTest;
use PHPUnit\Framework\TestCase;

final class SmokeTestTest extends TestCase
{
    public function testOfflineRunPassesAndNeverPrintsTheBearer(): void
    {
        $root = __DIR__ . '/../..';
        ob_start();
        $exitCode = SmokeTest::main(['smoke-test', $root . '/smoke-test.example.json', '--offline']);
        $output = (string) ob_get_clean();

        $token = json_decode((string) file_get_contents($root . '/tests/Fixtures/oauth-token.json'), true);
        \assert(\is_array($token) && \is_string($token['access_token']));
        self::assertSame(0, $exitCode);
        self::assertStringContainsString('PASS OAuth 2.0 token refresh', $output);
        self::assertStringNotContainsString(substr($token['access_token'], 0, 8), $output);
    }

    public function testVoucherPinIsNeverPrinted(): void
    {
        $root = __DIR__ . '/../..';
        $config = json_decode((string) file_get_contents($root . '/smoke-test.example.json'), true);
        \assert(\is_array($config) && \is_array($config['voucher']));
        $config['voucher'] += [
            'collect' => true,
            'customerPhonenumber' => '237699999999',
            'customerEmailaddress' => 'ops@partner.example',
        ];
        $config['voucher']['amount'] = 500;
        $path = (string) tempnam(sys_get_temp_dir(), 'smoke');
        file_put_contents($path, json_encode($config));
        ob_start();
        try {
            $exitCode = SmokeTest::main(['smoke-test', $path, '--offline']);
        } finally {
            $output = (string) ob_get_clean();
            unlink($path);
        }

        self::assertSame(0, $exitCode);
        self::assertStringNotContainsString('4711-0815-2342', $output);
        // collect response, verifytx row and history row
        self::assertSame(3, preg_match_all('/^ +pin += REDACTED$/m', $output));
    }
}
