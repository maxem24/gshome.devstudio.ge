<?php

namespace App\Jobs;

use App\Models\PortalAccount;
use App\Portals\PortalAccounts;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Пробный вход на портал после сохранения учётки. Вход ss.ge идёт до 90 с, поэтому не синхронно.
 * Берёт id, а не модель: пароль не должен попадать в сериализованную джобу.
 * Стёртая или пропавшая учётка — тихо ничего.
 */
class CheckPortalAccount implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Больше бюджета входа ss.ge (90 с) плюс запрос списка номеров. */
    public int $timeout = 120;

    public function __construct(public readonly int $accountId)
    {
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
}
