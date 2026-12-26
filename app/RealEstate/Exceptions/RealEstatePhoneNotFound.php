<?php

namespace App\RealEstate\Exceptions;

/** 404 на GET /listing-phones/{id}: запрос чужой или уже стёрт. */
final class RealEstatePhoneNotFound extends RealEstateBadRequest
{
    public function userMessage(): string
    {
        return __('gshome.listings.phone.lost');
    }
}
