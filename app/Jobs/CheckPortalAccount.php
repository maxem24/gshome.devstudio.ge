<?php

namespace App\Jobs;

use App\Models\PortalAccount;
use App\Portals\PortalAccounts;
use App\Portals\PortalAccountStatus;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

/**
 * Пробный вход на портал после сохранения учётки. Вход ss.ge идёт до 90 с, поэтому не синхронно.
 * Берёт id, а не модель: пароль не должен попадать в сериализованную джобу.
 * Стёртая или пропавшая учётка — тихо ничего.
 */
class CheckPortalAccount implements ShouldQueue
{
    use Queueable;

    /** Ожидание замка учётки — не попытка: первое же исключение — failed(). */
    public int $tries = 0;

    public int $maxExceptions = 1;

    public bool $failOnTimeout = true;

    /**
     * ss.ge через сборщика: вход и список номеров — по запросу с ожиданием до 50 с, плюс очередь на сайте.
     * Меньше замка учётки (PortalAction::LOCK_SECONDS) и timeout supervisor.
     */
    public int $timeout = 600;

    public function __construct(public readonly int $accountId)
    {
        // Из конфига, а не строкой: в тестах это portals-discard, чтобы джоба не ушла в рабочий Redis.
        $this->onConnection(config()->string('queue.portals_connection', 'redis-portals'));
        $this->onQueue('portals');
    }

    /**
     * Под тем же замком, что и публикация: сборщик выполняет запросы агента по одному, и проверка не должна
     * влезать между шагами публикации.
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('portal-account:'.$this->accountId))
                ->releaseAfter(PortalAction::RELEASE_SECONDS)
                ->expireAfter(PortalAction::LOCK_SECONDS),
        ];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(30);
    }

    public function handle(PortalAccounts $accounts): void
    {
        $account = PortalAccount::query()->find($this->accountId);
        if ($account === null) {
            return;
        }

        $accounts->check($account);
    }

    /** Воркер убит по таймауту или упал: учётка не должна остаться «проверяется» навсегда. */
    public function failed(Throwable $e): void
    {
        $account = PortalAccount::query()->find($this->accountId);
        if ($account === null || $account->status !== PortalAccountStatus::Checking) {
            return;
        }

        $account->status = PortalAccountStatus::Unavailable;
        $account->checked_at = now();
        $account->save();
    }
}
