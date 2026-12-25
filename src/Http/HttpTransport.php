<?php

declare(strict_types=1);

namespace Maviance\Smobilpay\Http;

use Closure;
use Maviance\Smobilpay\Auth\OAuth2TokenManager;
use Maviance\Smobilpay\Exception\SmobilpayApiException;
use Maviance\Smobilpay\Exception\SmobilpayParseException;
use Maviance\Smobilpay\Exception\SmobilpayTransportException;
use Maviance\Smobilpay\Model\ApiError;
use Maviance\Smobilpay\SmobilpayConfig;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * Request/response engine for the Smobilpay client.
 *
 * For each authenticated call:
 *  1. Resolves the URI from `baseUrl + path + query`.
 *  2. Asks the {@see OAuth2TokenManager} for a fresh bearer token
 *     (cached between calls).
 *  3. Attaches `Authorization: Bearer`, `x-api-version`, `Accept:
 *     application/json` headers (+ `Content-Type` on POST).
 *  4. Dispatches via the PSR-18 client and decodes the response body.
 *  5. On non-2xx, parses the body as {@see ApiError} and throws
 *     {@see SmobilpayApiException}.
 */
final class HttpTransport
{
    private const HEADER_AUTHORIZATION = 'Authorization';
    private const HEADER_API_VERSION = 'x-api-version';
    private const HEADER_ACCEPT = 'Accept';
    private const HEADER_CONTENT_TYPE = 'Content-Type';
    private const CONTENT_TYPE_JSON = 'application/json';

    public function __construct(
        private readonly SmobilpayConfig $config,
        private readonly ClientInterface $httpClient,
        private readonly RequestFactoryInterface $requestFactory,
        private readonly StreamFactoryInterface $streamFactory,
        private readonly OAuth2TokenManager $tokenManager,
        private readonly JsonSerializer $serializer,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Authenticated GET. `$type` is either a class name to hydrate a single
     * object, or `[ClassName::class]` to hydrate a list of that class.
     *
     * @template T of object
     * @param class-string<T>|array{0: class-string<T>} $type
     * @return T|list<T>
     */
    public function get(string $path, QueryParams $query, string|array $type): mixed
    {
        $body = $this->execute(fn () => $this->buildRequest('GET', $path, $query));

        return $this->serializer->decode($body, $type);
    }

    /**
     * Authenticated GET that returns the raw response body. Used by
     * endpoints whose response shape is a bare JSON primitive
     * (currently only `GET /v2/verify`, which returns `true`/`false`).
     */
    public function getRaw(string $path, QueryParams $query): string
    {
        return $this->execute(fn () => $this->buildRequest('GET', $path, $query));
    }

    /**
     * Authenticated POST with a JSON body.
     *
     * `$lostAnswerHint` is put in front of the error message when the request
     * was sent but its answer was lost or cannot be parsed.
     *
     * @template T of object
     * @param class-string<T>|array{0: class-string<T>} $type
     * @return T|list<T>
     */
    public function post(string $path, object $body, string|array $type, string $lostAnswerHint = ''): mixed
    {
        $json = $this->serializer->encode($body);
        $responseBody = $this->execute(fn () => $this->buildRequest('POST', $path, QueryParams::of())
            ->withHeader(self::HEADER_CONTENT_TYPE, self::CONTENT_TYPE_JSON)
            ->withBody($this->streamFactory->createStream($json)), $lostAnswerHint);

        try {
            return $this->serializer->decode($responseBody, $type);
        } catch (SmobilpayParseException $e) {
            throw $lostAnswerHint === '' ? $e : new SmobilpayParseException($lostAnswerHint . $e->getMessage(), $e);
        }
    }

    private function buildRequest(string $method, string $path, QueryParams $query): \Psr\Http\Message\RequestInterface
    {
        $uri = $this->resolveUri($path, $query);

        return $this->requestFactory->createRequest($method, $uri)
            ->withHeader(self::HEADER_API_VERSION, $this->config->apiVersion)
            ->withHeader(self::HEADER_ACCEPT, self::CONTENT_TYPE_JSON);
    }

    private function resolveUri(string $path, QueryParams $query): string
    {
        $base = rtrim($this->config->baseUrl, '/');
        $p = str_starts_with($path, '/') ? $path : '/' . $path;
        $uri = $base . $p;
        if (!$query->isEmpty()) {
            $uri .= '?' . $query->encode();
        }

        return $uri;
    }

    /**
     * Sends the request produced by $buildRequest, retrying once on a 401
     * after forcing a token refresh.
     *
     * $buildRequest is a factory because the retry needs a fresh request: the
     * body stream is single-use.
     * A 401 is returned at the auth layer before any business logic runs, so a
     * single refresh-and-retry is safe even for non-idempotent POSTs. The retry
     * is bounded to one attempt; a persistent 401 still throws
     * {@see SmobilpayApiException}.
     *
     * @param Closure(): \Psr\Http\Message\RequestInterface $buildRequest
     */
    private function execute(Closure $buildRequest, string $lostAnswerHint = ''): string
    {
        $bearer = $this->tokenManager->accessToken();
        $response = $this->send($buildRequest(), $bearer, $lostAnswerHint);
        if ($response->getStatusCode() === 401) {
            $response = $this->send($buildRequest(), $this->tokenManager->refresh($bearer), $lostAnswerHint);
        }

        $status = $response->getStatusCode();
        try {
            $body = (string) $response->getBody();
        } catch (RuntimeException $e) {
            // Some clients read the body only now, so a timeout can surface here.
            $this->logger?->warning('smobilpay.http.transport_error', ['error' => $e->getMessage()]);

            throw new SmobilpayTransportException(
                $lostAnswerHint . 'HTTP transport error: ' . $e->getMessage(),
                null,
                $e,
            );
        }
        $this->logger?->debug('smobilpay.http.response', [
            'status' => $status,
            'body_len' => \strlen($body),
        ]);
        if ($status >= 200 && $status < 300) {
            return $body;
        }
        $error = $this->tryParseError($body);

        throw new SmobilpayApiException($status, $error, $body);
    }

    /**
     * Performs a single HTTP attempt, mapping PSR-18 client failures to
     * {@see SmobilpayTransportException}.
     */
    private function send(
        \Psr\Http\Message\RequestInterface $request,
        #[SensitiveParameter]
        string $bearer,
        string $lostAnswerHint,
    ): \Psr\Http\Message\ResponseInterface {
        $this->logger?->debug('smobilpay.http.request', [
            'method' => $request->getMethod(),
            'uri' => (string) $request->getUri(),
        ]);
        try {
            return $this->httpClient->sendRequest(
                $request->withHeader(self::HEADER_AUTHORIZATION, 'Bearer ' . $bearer),
            );
        } catch (ClientExceptionInterface $e) {
            $this->logger?->warning('smobilpay.http.transport_error', ['error' => $e->getMessage()]);

            throw new SmobilpayTransportException(
                $lostAnswerHint . 'HTTP transport error: ' . $e->getMessage(),
                $e,
            );
        }
    }

    private function tryParseError(string $body): ?ApiError
    {
        if (trim($body) === '') {
            return null;
        }
        try {
            $parsed = $this->serializer->decode($body, ApiError::class);
        } catch (Throwable) {
            return null;
        }

        return $parsed instanceof ApiError ? $parsed : null;
    }
}
