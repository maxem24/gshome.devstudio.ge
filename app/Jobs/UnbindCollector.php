<?php

namespace App\Jobs;

use App\Models\User;
use App\Portals\CollectorBindings;
use App\RealEstate\Collector\CollectorApiException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Снять связку сотрудника с его программой JS Home Pro (блокировка, архив): с этого мака больше не публикуют. */
class UnbindCollector implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [30, 120, 600, 1800];

    public function __construct(public readonly int $userId)
    {
        $this->onConnection(config()->string('queue.portals_connection', 'redis-portals'));
        $this->onQueue('collector'); // не за 20-минутными публикациями в очереди portals
    }

    public function handle(CollectorBindings $bindings): void
    {
        $user = User::query()->find($this->userId);
        if ($user === null) {
            return;
        }
        try {
            $bindings->unbind($user);
        } catch (CollectorApiException $e) {
            if ($e->errorCode !== 'not_bound' && $e->httpStatus !== 404) {
                throw $e;
            }
        }
    }
}
