<?php

namespace App\Console\Commands;

use App\Presence\Presence;
use Illuminate\Console\Command;

/** Активность сотрудников: закрыть пропавшие сессии, удалить историю старше месяца. */
class PresenceSweep extends Command
{
    protected $signature = 'presence:sweep';

    protected $description = 'Закрыть сессии без сигнала и удалить активность старше месяца';

    public function handle(Presence $presence): int
    {
        [$closed, $deleted] = $presence->sweep();
        $this->info("Закрыто сессий: {$closed}, удалено старых: {$deleted}");

        return self::SUCCESS;
    }
}
