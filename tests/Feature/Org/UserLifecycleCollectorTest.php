<?php

namespace Tests\Feature\Org;

use App\Jobs\UnbindCollector;
use App\Models\User;
use App\Org\UserLifecycle;
use App\Portals\CollectorBindings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

/** Заблокированный или ушедший сотрудник не должен публиковать с чужого мака: связку с программой снимаем. */
class UserLifecycleCollectorTest extends TestCase
{
    use RefreshDatabase;

    public function test_block_and_archive_queue_unbind(): void
    {
        Queue::fake();
        $lead = User::factory()->teamLead()->create();
        $blocked = User::factory()->agent($lead)->create();
        $archived = User::factory()->agent($lead)->create();

        UserLifecycle::block($blocked);
        UserLifecycle::archive($archived, null, null);

        Queue::assertPushed(UnbindCollector::class, fn (UnbindCollector $job) => $job->userId === $blocked->id);
        Queue::assertPushed(UnbindCollector::class, fn (UnbindCollector $job) => $job->userId === $archived->id);
    }

    public function test_unbind_job_sends_delete_and_tolerates_missing_binding(): void
    {
        RealEstateFake::configure();
        $agent = User::factory()->agent(User::factory()->teamLead()->create())->create();
        Http::fake([RealEstateFake::URL.'/collector-bindings/'.$agent->id => Http::response(null, 204)]);

        (new UnbindCollector($agent->id))->handle(app(CollectorBindings::class));

        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE');
    }

    /** Смена пароля — рабочее место передают другому человеку: мак прежнего больше не публикует. */
    public function test_password_change_queues_unbind(): void
    {
        Queue::fake();
        $agent = User::factory()->agent(User::factory()->teamLead()->create())->create();

        UserLifecycle::changePassword($agent, 'new-password-123');

        Queue::assertPushed(UnbindCollector::class, fn (UnbindCollector $job) => $job->userId === $agent->id);
    }
}
