<?php

namespace App\RealEstate\Exceptions;

/** 429 phone_cooldown: этот номер уже запрашивали, повтор позже. */
final class RealEstatePhoneCooldown extends RealEstateException
{
    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct("Phone request cooling down, retry after {$retryAfter}s");
    }

    public function userMessage(): string
    {
        return __('gshome.listings.phone.cooldown');
    }
}
