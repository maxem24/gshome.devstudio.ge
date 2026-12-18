<?php

namespace App\Jobs;

use App\Models\PortalAccount;
use App\Portals\CollectorBindings;
use App\Portals\Portal;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Копия учётки портала агента на сайт Real Estate (для его программы JS Home Pro). Берёт id, а не модель:
 * пароль не попадает в сериализованную джобу. accountId = null — стереть учётку портала на сайте.
 */
class SyncCollectorCredentials implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(public readonly int $userId, public readonly Portal $portal, public readonly ?int $accountId)
    {
        $this->onConnection(config()->string('queue.portals_connection', 'redis-portals'));
        $this->onQueue('portals');
    }

    public function handle(CollectorBindings $bindings): void
    {
        if ($this->accountId === null) {
            $bindings->clear($this->userId, $this->portal);

            return;
        }
        $account = PortalAccount::query()->find($this->accountId);
        if ($account !== null) {
            $bindings->pushAccount($account);
        }
    }
}
