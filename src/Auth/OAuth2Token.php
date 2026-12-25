<?php

declare(strict_types=1);

namespace Maviance\Smobilpay\Auth;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use JsonSerializable;
use LogicException;
use SensitiveParameter;

/**
 * Cached OAuth 2.0 bearer token. Immutable; {@see OAuth2TokenManager}
 * replaces the instance on refresh. The bearer is masked in `var_dump()`,
 * `print_r()` and `json_encode()`, and `serialize()` throws.
 */
final readonly class OAuth2Token implements JsonSerializable
{
    public function __construct(
        #[SensitiveParameter]
        public string $accessToken,
        public string $tokenType,
        public DateTimeImmutable $expiresAt,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['accessToken' => '***'] + get_object_vars($this);
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->__debugInfo();
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException('OAuth2Token holds the bearer and cannot be serialized');
    }

    /**
     * True if `$now + $skew` is at or past `$expiresAt`.
     */
    public function isExpired(DateTimeInterface $now, DateInterval $skew): bool
    {
        $threshold = DateTimeImmutable::createFromInterface($now)->add($skew);

        return $threshold >= $this->expiresAt;
    }
}
