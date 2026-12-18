<?php

namespace Tests\Feature\Portals;

use App\Jobs\CheckPortalAccount;
use App\Jobs\PortalAction;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use ReflectionClass;
use Tests\TestCase;

/** Запросы через сборщика идут минутами (очередь, вход, загрузка фото): порядок сроков очереди должен держаться. */
class PortalActionTimeoutsTest extends TestCase
{
    private static function timeout(string $job): int
    {
        return (int) (new ReflectionClass($job))->getProperty('timeout')->getDefaultValue();
    }

    public function test_timeouts_are_ordered(): void
    {
        $supervisor = (int) config('horizon.defaults.supervisor-portals.timeout');
        $retryAfter = (int) config('queue.connections.redis-portals.retry_after');

        $this->assertGreaterThanOrEqual(1200, self::timeout(PortalAction::class));
        $this->assertLessThan(PortalAction::LOCK_SECONDS, self::timeout(PortalAction::class));
        $this->assertLessThan($supervisor, PortalAction::LOCK_SECONDS);
        $this->assertLessThan($retryAfter, $supervisor);
        $this->assertLessThan(PortalAction::LOCK_SECONDS, self::timeout(CheckPortalAccount::class));
    }

    public function test_check_and_publish_share_account_lock(): void
    {
        $check = (new CheckPortalAccount(7))->middleware()[0];
        $publish = (new ReflectionClass(PortalAction::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(PortalAction::class, 'accountId'))->setValue($publish, 7);

        $this->assertInstanceOf(WithoutOverlapping::class, $check);
        $this->assertSame($publish->middleware()[0]->key, $check->key);
    }

    public function test_portals_run_in_parallel_for_different_agents(): void
    {
        foreach (['production', 'local'] as $env) {
            $this->assertGreaterThanOrEqual(4, (int) config("horizon.environments.$env.supervisor-portals.maxProcesses"), $env);
        }
    }
}
