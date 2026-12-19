<?php

namespace App\Portals;

use App\Models\PortalAccount;
use App\Portals\MyHome\MyHomeAuth;
use App\Portals\MyHome\MyHomeClient;
use App\Portals\MyHome\MyHomeMapper;
use App\Portals\SsGe\SsGeClient;
use App\Portals\SsGe\SsGeGateway;
use App\Portals\SsGe\SsGeMapper;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Единственный способ получить клиент портала: он входит от учётки конкретного агента. */
final class PortalClients
{
    /**
     * @param  ?string  $keyPrefix  префикс request_key запросов ss.ge через сборщика: одна попытка действия — свой префикс
     */
    public static function for(Portal $portal, PortalAccount $account, ?string $keyPrefix = null): PortalClient
    {
        if ($account->portal !== $portal) {
            throw new InvalidArgumentException("Учётка {$account->id} относится к другому порталу ({$account->portal->value}), а не к {$portal->value}.");
        }
        if (! $account->exists || $account->trashed()) {
            throw new InvalidArgumentException("Учётка {$account->id} не сохранена или удалена.");
        }

        return match ($portal) {
            Portal::MyHome => new MyHomeClient(new MyHomeAuth($account), app(MyHomeMapper::class), app(PhotoFetcher::class)),
            // ss.ge — только руками сборщика агента (Cloudflare не пускает сервер с 13.12). Шлюз берём из контейнера:
            // тесты подменяют его на прямые запросы к ss.ge.
            Portal::SsGe => new SsGeClient(
                app(SsGeGateway::class, ['account' => $account, 'keyPrefix' => $keyPrefix ?? 'gsh-'.Str::uuid()]),
                app(SsGeMapper::class),
            ),
        };
    }
}
