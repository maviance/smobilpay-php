<?php

declare(strict_types=1);

namespace Maviance\Smobilpay\Tests\Integration;

use Http\Client\Exception\NetworkException;
use Maviance\Smobilpay\Exception\SmobilpayApiException;
use Maviance\Smobilpay\Exception\SmobilpayParseException;
use Maviance\Smobilpay\Exception\SmobilpayTransportException;
use Maviance\Smobilpay\Model\CollectionRequest;
use Maviance\Smobilpay\Model\CollectionResponse;
use Maviance\Smobilpay\Model\PaymentStatusType;
use Nyholm\Psr7\Request;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;

final class ConfirmApiTest extends ApiTestCase
{
    private const HINT = 'may have been executed, check /v2/verifytx by trid before paying again';

    private function collectionRequest(): CollectionRequest
    {
        return new CollectionRequest(
            quoteId: Uuid::fromString('0e1f7f4a-3b2c-4a8d-9d1f-1f5d2c3a4b6e'),
            customerPhonenumber: '237699999999',
            customerEmailaddress: 'customer@example.com',
        );
    }

    public function testCollectPostsJsonAndHydratesResponse(): void
    {
        $this->http->addResponse($this->jsonFixture(200, 'collect-response.json'));
        $request = new CollectionRequest(
            quoteId: Uuid::fromString('0e1f7f4a-3b2c-4a8d-9d1f-1f5d2c3a4b6e'),
            customerPhonenumber: '237699999999',
            customerEmailaddress: 'customer@example.com',
            customerName: 'Jane Doe',
            trid: 'ORDER-2026-05-02-0001',
            tag: 'retail-front-desk',
        );
        $response = $this->client->confirm()->collect($request);

        $req = $this->lastApiRequest();
        $this->assertApiRequest($req, 'POST', '/v2/collectstd', '');
        self::assertSame('application/json', $req->getHeaderLine('Content-Type'));
        $sent = json_decode((string) $req->getBody(), true);
        self::assertIsArray($sent);
        self::assertSame('0e1f7f4a-3b2c-4a8d-9d1f-1f5d2c3a4b6e', $sent['quoteId']);
        self::assertSame('Jane Doe', $sent['customerName']);
        self::assertArrayNotHasKey('callbackUrl', $sent, 'null fields must be omitted');

        self::assertInstanceOf(CollectionResponse::class, $response);
        self::assertSame('PTN-202605020800001', $response->ptn);
        self::assertSame(PaymentStatusType::PENDING, $response->status);
    }

    /**
     * The server sends null for these fields on payments that did go through.
     */
    public function testCollectAcceptsNullOptionalFields(): void
    {
        $body = json_decode((string) $this->jsonFixture(200, 'collect-response.json')->getBody(), true);
        \assert(\is_array($body));
        $body = array_merge($body, ['trid' => null, 'pin' => null, 'tag' => null, 'payItemId' => null]);
        $this->http->addResponse(new Response(200, [], (string) json_encode($body)));

        $response = $this->client->confirm()->collect($this->collectionRequest());

        self::assertSame('PTN-202605020800001', $response->ptn);
        self::assertNull($response->payItemId);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function responsesWithoutPtn(): array
    {
        $rest = '"timestamp":"2026-05-02T08:34:12+00:00","status":"SUCCESS","payItemId":"PI-X"}';

        return [
            'empty body'   => [''],
            'null'         => ['null'],
            'empty object' => ['{}'],
            'html'         => ['<html>OK</html>'],
            'ptn missing'  => ['{' . $rest],
            'ptn null'     => ['{"ptn":null,' . $rest],
            'ptn empty'    => ['{"ptn":"",' . $rest],
            'ptn blank'    => ['{"ptn":"  ",' . $rest],
        ];
    }

    #[DataProvider('responsesWithoutPtn')]
    public function testCollectWithoutPtnIsNeverASuccess(string $body): void
    {
        $this->http->addResponse(new Response(200, [], $body));
        $this->expectException(SmobilpayParseException::class);
        $this->expectExceptionMessage('may have been executed, check /v2/verifytx by trid');
        $this->client->confirm()->collect($this->collectionRequest());
    }

    /**
     * @return array<string, array{int, string, int|null}>
     */
    public static function uncertainErrors(): array
    {
        return [
            '504 with html'     => [504, '<html><body>Gateway Time-out</body></html>', null],
            '500 with envelope' => [500, '{"respCode":50001,"devMsg":"core failure"}', 50001],
            '408 without body'  => [408, '', null],
        ];
    }

    #[DataProvider('uncertainErrors')]
    public function testCollectErrorThatDoesNotProveARejectionSaysSo(int $status, string $body, ?int $respCode): void
    {
        $this->http->addResponse(new Response($status, [], $body));
        try {
            $this->client->confirm()->collect($this->collectionRequest());
            self::fail('Expected SmobilpayApiException');
        } catch (SmobilpayApiException $e) {
            self::assertSame($status, $e->httpStatus());
            self::assertSame($respCode, $e->error()?->respCode);
            self::assertSame($body, $e->rawBody());
            self::assertStringContainsString('HTTP ' . $status, $e->getMessage());
            self::assertStringContainsString(
                'may have been executed, check /v2/verifytx by trid before paying again',
                $e->getMessage(),
            );
        }
    }

    public function testCollectWithABrokenConnectionSaysThePaymentMayHaveBeenExecuted(): void
    {
        $this->client->tokens()->accessToken();
        $cause = new NetworkException('Connection reset', new Request('POST', 'https://api.example.invalid'));
        $this->http->addException($cause);
        try {
            $this->client->confirm()->collect($this->collectionRequest());
            self::fail('Expected SmobilpayTransportException');
        } catch (SmobilpayTransportException $e) {
            self::assertStringContainsString(self::HINT, $e->getMessage());
            self::assertStringContainsString('Connection reset', $e->getMessage());
            self::assertSame($cause, $e->psr18Exception());
            self::assertSame($cause, $e->getPrevious());
        }
    }

    public function testCollectWithAnUnreadableBodySaysThePaymentMayHaveBeenExecuted(): void
    {
        $this->http->addResponse($this->responseWithUnreadableBody());
        $this->expectException(SmobilpayTransportException::class);
        $this->expectExceptionMessage(self::HINT);
        $this->client->confirm()->collect($this->collectionRequest());
    }

    public function testCollectWithAnInvalidDateSaysThePaymentMayHaveBeenExecuted(): void
    {
        $body = json_decode((string) $this->jsonFixture(200, 'collect-response.json')->getBody(), true);
        \assert(\is_array($body));
        $body['timestamp'] = "2026-05-02\0T08:34:12Z";
        $this->http->addResponse(new Response(200, [], (string) json_encode($body)));
        $this->expectException(SmobilpayParseException::class);
        $this->expectExceptionMessage(self::HINT);
        $this->client->confirm()->collect($this->collectionRequest());
    }

    public function testCollectWithoutATokenDoesNotSuggestAnExecutedPayment(): void
    {
        $this->http->addException(
            new NetworkException('Connection refused', new Request('POST', 'https://api.example.invalid')),
        );
        try {
            $this->client->confirm()->collect($this->collectionRequest());
            self::fail('Expected SmobilpayTransportException');
        } catch (SmobilpayTransportException $e) {
            self::assertSame('OAuth token request failed: Connection refused', $e->getMessage());
        }
    }

    public function testCollectWithAFailedTokenRefreshDoesNotSuggestAnExecutedPayment(): void
    {
        $this->http->addResponse(new Response(401));
        $this->http->addResponse($this->responseWithUnreadableBody());
        try {
            $this->client->confirm()->collect($this->collectionRequest());
            self::fail('Expected SmobilpayTransportException');
        } catch (SmobilpayTransportException $e) {
            self::assertSame('OAuth token request failed: Operation timed out', $e->getMessage());
        }
    }

    public function testCollectThatCannotBeEncodedDoesNotSuggestAnExecutedPayment(): void
    {
        $request = new CollectionRequest(
            quoteId: Uuid::fromString('0e1f7f4a-3b2c-4a8d-9d1f-1f5d2c3a4b6e'),
            customerPhonenumber: '237699999999',
            customerEmailaddress: 'customer@example.com',
            customerName: "Ren\xE9", // Latin-1, not UTF-8
        );
        try {
            $this->client->confirm()->collect($request);
            self::fail('Expected SmobilpayParseException');
        } catch (SmobilpayParseException $e) {
            self::assertStringNotContainsString('executed', $e->getMessage());
            self::assertSame([], $this->http->getRequests());
        }
    }

    public function testCollectRejectionDoesNotSuggestAnExecutedPayment(): void
    {
        $this->http->addResponse(new Response(400, [], '{"respCode":40001,"devMsg":"invalid quoteId"}'));
        try {
            $this->client->confirm()->collect($this->collectionRequest());
            self::fail('Expected SmobilpayApiException');
        } catch (SmobilpayApiException $e) {
            self::assertSame(
                'Smobilpay API error (HTTP 400, respCode=40001): invalid quoteId',
                $e->getMessage(),
            );
        }
    }

    public function testQuoteExpired498SurfacesAsApiException(): void
    {
        $this->http->addResponse($this->jsonFixture(498, 'error-quote-expired-498.json'));
        $request = new CollectionRequest(
            quoteId: Uuid::fromString('0e1f7f4a-3b2c-4a8d-9d1f-1f5d2c3a4b6e'),
            customerPhonenumber: '237699999999',
            customerEmailaddress: 'customer@example.com',
        );
        try {
            $this->client->confirm()->collect($request);
            self::fail('Expected SmobilpayApiException');
        } catch (SmobilpayApiException $e) {
            self::assertSame(498, $e->httpStatus());
            self::assertNotNull($e->error());
            self::assertSame(49801, $e->error()->respCode);
        }
    }
}
