<?php

namespace Tests\Feature\Portals;

use App\Jobs\CheckPortalAccount;
use App\Jobs\PortalAction;
use App\Jobs\SyncCollectorCredentials;
use App\Jobs\UnbindCollector;
use App\Portals\Portal;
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

    /** Копия учётки и отвязка не ждут за 20-минутными публикациями: своя очередь и свой supervisor в обоих окружениях. */
    public function test_collector_jobs_have_their_own_queue_and_supervisor(): void
    {
        foreach ([new SyncCollectorCredentials(1, Portal::SsGe, null), new UnbindCollector(1)] as $job) {
            $this->assertSame('collector', $job->queue, $job::class);
        }
        $this->assertSame(['collector'], config('horizon.defaults.supervisor-collector.queue'));
        $this->assertSame('redis-portals', config('horizon.defaults.supervisor-collector.connection'));
        foreach (['production', 'local'] as $env) {
            $this->assertArrayHasKey('supervisor-collector', config("horizon.environments.$env"), $env);
        }
    }
}
