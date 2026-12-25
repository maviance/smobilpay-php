<?php

declare(strict_types=1);

namespace Maviance\Smobilpay\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use Http\Mock\Client as MockHttpClient;
use Maviance\Smobilpay\Exception\SmobilpayConfigException;
use Maviance\Smobilpay\Exception\SmobilpayTransportException;
use Maviance\Smobilpay\Model\Account;
use Maviance\Smobilpay\Model\PaymentStatus;
use Maviance\Smobilpay\Model\PaymentStatusType;
use Maviance\Smobilpay\Model\Ping;
use Maviance\Smobilpay\SmobilpayClient;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;

final class VerifyApiTest extends ApiTestCase
{
    /**
     * The verifytx fixture with some fields of its only row replaced.
     *
     * @param array<string, mixed> $overrides
     */
    private function verifytxResponse(array $overrides): Response
    {
        $rows = json_decode((string) $this->jsonFixture(200, 'verifytx.json')->getBody(), true);
        \assert(\is_array($rows) && \is_array($rows[0]));
        $rows[0] = array_merge($rows[0], $overrides);

        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($rows));
    }

    public function testPing(): void
    {
        $this->http->addResponse($this->jsonFixture(200, 'ping.json'));
        $pong = $this->client->verify()->ping();
        $this->assertApiRequest($this->lastApiRequest(), 'GET', '/v2/ping', '');
        self::assertInstanceOf(Ping::class, $pong);
        self::assertSame('3.0.0', $pong->version);
    }

    public function testFailedBodyReadSurfacesAsTransportException(): void
    {
        $this->http->addResponse($this->responseWithUnreadableBody());
        $this->expectException(SmobilpayTransportException::class);
        $this->client->verify()->ping();
    }

    public function testFailedTokenBodyReadSurfacesAsTransportException(): void
    {
        $http = new MockHttpClient();
        $http->addResponse($this->responseWithUnreadableBody());
        $client = SmobilpayClient::create($this->config, $http, $this->factory, $this->factory);
        $this->expectException(SmobilpayTransportException::class);
        $client->verify()->ping();
    }

    public function testRetryAfter401UsesTheRefreshedTokenAndMintsOnce(): void
    {
        // The refreshed token lives shorter than the refresh skew, so asking the
        // token manager again for the retry would mint a second time.
        $this->http->addResponse(new Response(401));
        $this->http->addResponse(new Response(200, [], '{"access_token":"refreshed","expires_in":10}'));
        $this->http->addResponse($this->jsonFixture(200, 'ping.json'));

        $this->client->verify()->ping();

        // mint, ping(401), re-mint, ping(200)
        self::assertCount(4, $this->http->getRequests());
        self::assertSame('Bearer refreshed', $this->lastApiRequest()->getHeaderLine('Authorization'));
    }

    public function testRetryAfter401UsesATokenMintedByAnotherProcess(): void
    {
        // Two workers share the PSR-16 cache.
        $config = $this->config->withTokenCache(new Psr16Cache(new ArrayAdapter()));
        $a = SmobilpayClient::create($config, $this->http, $this->factory, $this->factory);
        $b = SmobilpayClient::create($config, $this->http, $this->factory, $this->factory);
        $a->tokens()->accessToken();
        $this->http->addResponse(new Response(200, [], '{"access_token":"minted-by-b","expires_in":3600}'));
        $b->tokens()->refresh();

        $this->http->addResponse(new Response(401));
        $this->http->addResponse($this->jsonFixture(200, 'ping.json'));
        $a->verify()->ping();

        // mint by a, mint by b, ping(401), ping(200)
        self::assertCount(4, $this->http->getRequests());
        self::assertSame('Bearer minted-by-b', $this->lastApiRequest()->getHeaderLine('Authorization'));
    }

    public function testAccount(): void
    {
        $this->http->addResponse($this->jsonFixture(200, 'account.json'));
        $acct = $this->client->verify()->account();
        $this->assertApiRequest($this->lastApiRequest(), 'GET', '/v2/account', '');
        self::assertInstanceOf(Account::class, $acct);
        self::assertSame(1245.32, $acct->balance);
        self::assertSame('Jane Operator', $acct->agentName);
    }

    public function testVerifyTransactionByPtn(): void
    {
        $this->http->addResponse($this->jsonFixture(200, 'verifytx.json'));
        $rows = $this->client->verify()->verifyTransaction(ptn: 'PTN-202605020800001');
        $this->assertApiRequest(
            $this->lastApiRequest(),
            'GET',
            '/v2/verifytx',
            'ptn=PTN-202605020800001',
        );
        self::assertContainsOnlyInstancesOf(PaymentStatus::class, $rows);
        self::assertSame(PaymentStatusType::SUCCESS, $rows[0]->status);
        self::assertNotNull($rows[0]->commission);
        self::assertSame(25.25, $rows[0]->commission->earnings);
    }

    /**
     * @return array<string, array{int|string, PaymentStatusType}>
     */
    public static function statuses(): array
    {
        return [
            'pending'            => ['PENDING', PaymentStatusType::PENDING],
            'success'            => ['SUCCESS', PaymentStatusType::SUCCESS],
            'errored'            => ['ERRORED', PaymentStatusType::ERRORED],
            'reversed'           => ['REVERSED', PaymentStatusType::REVERSED],
            'debited'            => ['DEBITED', PaymentStatusType::DEBITED],
            'in process'         => ['INPROCESS', PaymentStatusType::INPROCESS],
            'investigation'      => ['UNDERINVESTIGATION', PaymentStatusType::UNDERINVESTIGATION],
            'errored + refunded' => ['ERROREDREFUNDED', PaymentStatusType::ERROREDREFUNDED],
            'new server value'   => ['SOMETHING_NEW', PaymentStatusType::UNKNOWN],
            'numeric value'      => [7, PaymentStatusType::UNKNOWN],
        ];
    }

    #[DataProvider('statuses')]
    public function testVerifyTransactionDecodesEveryStatus(int|string $wire, PaymentStatusType $expected): void
    {
        $this->http->addResponse($this->verifytxResponse(['status' => $wire]));
        $rows = $this->client->verify()->verifyTransaction(trid: 'ORDER-2026-05-02-0001');
        self::assertSame($expected, $rows[0]->status);
    }

    public function testVerifyTransactionRequiresAtLeastOne(): void
    {
        $this->expectException(SmobilpayConfigException::class);
        $this->client->verify()->verifyTransaction();
    }

    /**
     * Regression: the acceptance environment returns `"errorCode": null` on
     * /v2/verifytx even though the spec types it as a number. Confirm we
     * decode that without a SmobilpayParseException.
     */
    public function testVerifyTransactionAcceptsNullErrorCode(): void
    {
        $this->http->addResponse($this->jsonFixture(200, 'verifytx-null-errorcode.json'));
        $rows = $this->client->verify()->verifyTransaction(ptn: 'PTN-202605020800001');
        self::assertCount(1, $rows);
        self::assertNull($rows[0]->errorCode);
    }

    /**
     * The server passes errorCode through from the core system, where it is
     * a number or a string, and sends prices as strings.
     */
    public function testVerifyTransactionAcceptsStringErrorCodeAndPrices(): void
    {
        $this->http->addResponse($this->verifytxResponse([
            'errorCode' => 'VAS_ITEM_NOT_FOUND',
            'priceLocalCur' => '1234.00',
            'priceSystemCur' => '1.88',
        ]));
        $rows = $this->client->verify()->verifyTransaction(ptn: 'PTN-202605020800001');
        self::assertSame('VAS_ITEM_NOT_FOUND', $rows[0]->errorCode);
        self::assertSame(1234.0, $rows[0]->priceLocalCur);
        self::assertSame(1.88, $rows[0]->priceSystemCur);
    }

    public function testVerifyTransactionKeepsNumericErrorCode(): void
    {
        $this->http->addResponse($this->verifytxResponse(['errorCode' => 703107]));
        $rows = $this->client->verify()->verifyTransaction(ptn: 'PTN-202605020800001');
        self::assertSame(703107, $rows[0]->errorCode);
    }

    public function testHistoryByPtn(): void
    {
        $this->http->addResponse($this->jsonFixture(200, 'history.json'));
        $rows = $this->client->verify()->historyByPtn('PTN-202605020800001');
        $this->assertApiRequest(
            $this->lastApiRequest(),
            'GET',
            '/v2/historystd',
            'ptn=PTN-202605020800001',
        );
        self::assertCount(2, $rows);
    }

    public function testHistoryByDateRangeEncodesAtomBoundsAtUtc(): void
    {
        $this->http->addResponse($this->jsonFixture(200, 'history.json'));
        $from = new DateTimeImmutable('2026-04-25T12:34:56+02:00');
        $to = new DateTimeImmutable('2026-05-02T18:00:00+02:00');
        $this->client->verify()->historyByDateRange($from, $to);

        $req = $this->lastApiRequest();
        $query = $req->getUri()->getQuery();
        self::assertStringContainsString('timestamp_from=2026-04-25T00%3A00%3A00%2B00%3A00', $query);
        self::assertStringContainsString('timestamp_to=2026-05-02T23%3A59%3A59%2B00%3A00', $query);
    }

    public function testHistoryByDateRangeKeepsTheCallersCalendarDates(): void
    {
        $this->http->addResponse($this->jsonFixture(200, 'history.json'));
        // Midnight in Douala (UTC+1) is still the previous day in UTC.
        $douala = new DateTimeZone('Africa/Douala');
        $this->client->verify()->historyByDateRange(
            new DateTimeImmutable('2026-05-01', $douala),
            new DateTimeImmutable('2026-05-31', $douala),
        );

        self::assertSame(
            'timestamp_from=2026-05-01T00%3A00%3A00%2B00%3A00&timestamp_to=2026-05-31T23%3A59%3A59%2B00%3A00',
            $this->lastApiRequest()->getUri()->getQuery(),
        );
    }

    public function testHistoryByDateRangeAcceptsOneDayInAnyOrderOfTime(): void
    {
        $this->http->addResponse($this->jsonFixture(200, 'history.json'));
        $this->client->verify()->historyByDateRange(
            new DateTimeImmutable('2026-05-02T18:00:00+01:00'),
            new DateTimeImmutable('2026-05-02T08:00:00+01:00'),
        );

        self::assertSame(
            'timestamp_from=2026-05-02T00%3A00%3A00%2B00%3A00&timestamp_to=2026-05-02T23%3A59%3A59%2B00%3A00',
            $this->lastApiRequest()->getUri()->getQuery(),
        );
    }

    public function testHistoryByDateRangeRejectsReversedRange(): void
    {
        $this->expectException(SmobilpayConfigException::class);
        $this->client->verify()->historyByDateRange(
            new DateTimeImmutable('2026-05-02'),
            new DateTimeImmutable('2026-04-25'),
        );
    }
}
