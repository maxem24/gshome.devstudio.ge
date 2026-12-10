<?php

namespace App\Jobs;

use App\Models\PortalAccount;
use App\Portals\PortalAccounts;
use App\Portals\PortalAccountStatus;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Пробный вход на портал после сохранения учётки. Вход ss.ge идёт до 90 с, поэтому не синхронно.
 * Берёт id, а не модель: пароль не должен попадать в сериализованную джобу.
 * Стёртая или пропавшая учётка — тихо ничего.
 */
class CheckPortalAccount implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /**
     * Худший случай ss.ge: вход 90 с + профиль 30 с + список номеров 30 с + возможный повторный вход.
     * Меньше timeout supervisor (340) и retry_after подключения redis-portals (400).
     */
    public int $timeout = 170;

    public function __construct(public readonly int $accountId)
    {
        // Из конфига, а не строкой: в тестах это portals-discard, чтобы джоба не ушла в рабочий Redis.
        $this->onConnection(config()->string('queue.portals_connection', 'redis-portals'));
        $this->onQueue('portals');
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
