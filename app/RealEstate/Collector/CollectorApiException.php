<?php

namespace App\RealEstate\Collector;

use RuntimeException;

/**
 * Отказ API порталов Real Estate при постановке (HTTP 4xx/5xx) или нет связи (errorCode = unavailable).
 * В тексте только код и HTTP-статус: тело ответа может повторять присланное (пароль), поэтому его не берём.
 */
final class CollectorApiException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, public readonly int $httpStatus)
    {
        parent::__construct("Real Estate portals API: {$errorCode} (HTTP {$httpStatus})");
    }
}
