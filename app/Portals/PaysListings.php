<?php

namespace App\Portals;

use App\Portals\Exceptions\PortalException;

/**
 * Портал, у которого созданное объявление сверх бесплатного лимита ждёт оплаты (MyHome: вкладка «Unpaid»).
 */
interface PaysListings
{
    /**
     * Оплатить размещение объявления с баланса учётки. Вызывать, только если портал показывает «не оплачено»:
     * у активного объявления оплата списала бы деньги ещё раз.
     *
     * @throws PortalException
     */
    public function pay(string $externalId): void;
}
