<?php

declare(strict_types=1);

namespace Maviance\Smobilpay\Api;

use Maviance\Smobilpay\Exception\SmobilpayApiException;
use Maviance\Smobilpay\Exception\SmobilpayParseException;
use Maviance\Smobilpay\Http\HttpTransport;
use Maviance\Smobilpay\Model\CollectionRequest;
use Maviance\Smobilpay\Model\CollectionResponse;

/**
 * Execute payment collections against a previously-issued quote. Backed by
 * the partner spec `Confirm` tag.
 */
final class ConfirmApi
{
    private const MAY_BE_EXECUTED =
        'The payment may have been executed, check /v2/verifytx by trid before paying again. ';

    public function __construct(private readonly HttpTransport $transport)
    {
    }

    /**
     * `POST /v2/collectstd` — execute a payment collection against a valid
     * (unexpired) quote.
     *
     * An HTTP 498 response indicates the quote has expired; re-quote before
     * retrying.
     *
     * An HTTP 408 or 5xx, a transport error or an unusable response does not
     * prove that the payment was rejected. Look it up by `trid` with
     * {@see VerifyApi::verifyTransaction()} before paying again.
     */
    public function collect(CollectionRequest $request): CollectionResponse
    {
        try {
            /** @var CollectionResponse $r */
            $r = $this->transport->post(
                '/v2/collectstd',
                $request,
                CollectionResponse::class,
                self::MAY_BE_EXECUTED,
            );
        } catch (SmobilpayApiException $e) {
            // A gateway can time out after the core system executed the payment.
            if ($e->httpStatus !== 408 && $e->httpStatus < 500) {
                throw $e;
            }
            throw new SmobilpayApiException($e->httpStatus, $e->error, $e->rawBody, $e, self::MAY_BE_EXECUTED);
        }
        if (trim($r->ptn) === '') {
            throw new SmobilpayParseException(
                self::MAY_BE_EXECUTED . 'Field "ptn" of the collection response is blank',
            );
        }

        return $r;
    }
}
