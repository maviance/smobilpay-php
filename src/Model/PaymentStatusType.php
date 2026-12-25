<?php

declare(strict_types=1);

namespace Maviance\Smobilpay\Model;

/**
 * Payment processing status.
 *
 * Note: when the request header `x-api-version: 3.0.0` is set, the server
 * rewrites `SUCCESS` to `PENDING` on {@see CollectionResponse::$status}.
 * Subsequent calls to `/v2/historystd` or `/v2/verifytx` return the final
 * status once the payment clears.
 *
 * `PENDING`, `DEBITED`, `INPROCESS`, `UNDERINVESTIGATION` and `UNKNOWN` are
 * not final: keep polling `/v2/verifytx`, and do not pay again. `UNKNOWN`
 * stands for any status this client version does not know.
 */
enum PaymentStatusType: string
{
    case REVERSED = 'REVERSED';
    case PENDING = 'PENDING';
    case ERRORED = 'ERRORED';
    case SUCCESS = 'SUCCESS';
    case DEBITED = 'DEBITED';
    case INPROCESS = 'INPROCESS';
    case UNDERINVESTIGATION = 'UNDERINVESTIGATION';
    case ERROREDREFUNDED = 'ERROREDREFUNDED';
    case UNKNOWN = 'UNKNOWN';
}
