<?php

namespace App\Portals;

use App\Models\PortalAccount;
use App\Portals\MyHome\MyHomeAuth;
use App\Portals\MyHome\MyHomeClient;
use App\Portals\MyHome\MyHomeMapper;
use App\Portals\SsGe\SsGeAuth;
use App\Portals\SsGe\SsGeClient;
use App\Portals\SsGe\SsGeMapper;
use InvalidArgumentException;

/** Единственный способ получить клиент портала: он входит от учётки конкретного агента. */
final class PortalClients
{
    public static function for(Portal $portal, PortalAccount $account): PortalClient
    {
        if ($account->portal !== $portal) {
            throw new InvalidArgumentException("Учётка {$account->id} относится к другому порталу ({$account->portal->value}), а не к {$portal->value}.");
        }
        if (! $account->exists || $account->trashed()) {
            throw new InvalidArgumentException("Учётка {$account->id} не сохранена или удалена.");
        }

        return match ($portal) {
            Portal::MyHome => new MyHomeClient(new MyHomeAuth($account), app(MyHomeMapper::class), app(PhotoFetcher::class)),
            Portal::SsGe => new SsGeClient(new SsGeAuth($account), app(SsGeMapper::class), app(PhotoFetcher::class)),
        };
    }
}
