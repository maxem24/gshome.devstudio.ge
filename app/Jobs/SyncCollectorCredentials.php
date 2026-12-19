<?php

namespace App\Jobs;

use App\Models\PortalAccount;
use App\Portals\CollectorBindings;
use App\Portals\Portal;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * Копия учётки портала агента на сайт Real Estate (для его программы JS Home Pro). Берёт id, а не модель:
 * пароль не попадает в сериализованную джобу. Отправляет текущую учётку агента на этом портале; её нет — стирает на сайте.
 * accountId — какая учётка была причиной (null — стёрли), для журнала очереди.
 */
class SyncCollectorCredentials implements ShouldQueue
{
    use Queueable;

    /** Ожидание замка — не попытка: считаем только сбои. */
    public int $tries = 0;

    public int $maxExceptions = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHour();
    }

    /**
     * Джобы одного агента и портала — по одной: иначе поздняя очистка старой учётки может стереть уже присланную новую.
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('collector-credentials:'.$this->userId.':'.$this->portal->value))->releaseAfter(5)->expireAfter(120)];
    }

    public function __construct(public readonly int $userId, public readonly Portal $portal, public readonly ?int $accountId)
    {
        $this->onConnection(config()->string('queue.portals_connection', 'redis-portals'));
        $this->onQueue('collector'); // не за 20-минутными публикациями в очереди portals
    }

    public function handle(CollectorBindings $bindings): void
    {
        // Всегда отправляем то, что есть сейчас, а не то, что было при постановке: учётку могли стереть или ввести новую.
        $current = PortalAccount::query()->where('user_id', $this->userId)->where('portal', $this->portal->value)->first();
        if ($current === null) {
            $bindings->clear($this->userId, $this->portal);

            return;
        }
        $bindings->pushAccount($current);
    }
}
