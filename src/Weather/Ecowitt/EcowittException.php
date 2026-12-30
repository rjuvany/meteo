<?php

declare(strict_types=1);

namespace Meteo\Weather\Ecowitt;

/**
 * Ecowitt API failure. Messages never contain credentials.
 */
final class EcowittException extends \RuntimeException
{
    /** API codes worth retrying: system busy, over the limit. */
    private const array RETRYABLE_API_CODES = [-1, 45001];

    private const array MESSAGES = [
        -1 => 'System is busy',
        40000 => 'Illegal parameter',
        40010 => 'Illegal Application_Key parameter',
        40011 => 'Illegal Api_Key parameter',
        40012 => 'Illegal MAC/IMEI parameter',
        40013 => 'Illegal start_date parameter',
        40014 => 'Illegal end_date parameter',
        40015 => 'Illegal cycle_type parameter',
        40016 => 'Illegal call_back parameter',
        40017 => 'Missing Application_Key parameter',
        40018 => 'Missing Api_Key parameter',
        40019 => 'Missing MAC parameter',
        40020 => 'Missing start_date parameter',
        40021 => 'Missing end_date parameter',
        40022 => 'Illegal voucher type',
        43001 => 'Needs other service support',
        44001 => 'Media file or data packet is null',
        45001 => 'Over the limit or other error',
        46001 => 'No existing request',
        47001 => 'Parse JSON/XML contents error',
        48001 => 'Privilege problem',
    ];

    public function __construct(
        string $message,
        public readonly ?int $apiCode = null,
        public readonly ?int $httpStatus = null,
        public readonly bool $retryable = false,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function fromApiCode(int $code, string $apiMessage = ''): self
    {
        $known = self::MESSAGES[$code] ?? 'Unknown error';
        $detail = $apiMessage !== '' && strcasecmp($apiMessage, $known) !== 0 ? " ({$apiMessage})" : '';

        return new self(
            sprintf('Ecowitt API error %d: %s%s', $code, $known, $detail),
            $code,
            null,
            in_array($code, self::RETRYABLE_API_CODES, true),
        );
    }

    public function isCredentialError(): bool
    {
        return in_array($this->apiCode, [40010, 40011, 40012, 40017, 40018, 40019, 48001], true);
    }

    public function isInvalidCycleType(): bool
    {
        return $this->apiCode === 40015;
    }

    public function isNoData(): bool
    {
        return $this->apiCode === 44001;
    }
}
