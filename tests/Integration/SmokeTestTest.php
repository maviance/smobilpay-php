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
}
