<?php

namespace Tests\Feature\Portals;

use App\Crm\Exceptions\CrmForbidden;
use App\Crm\Journal;
use App\Enums\Direction;
use App\Enums\PhoneKind;
use App\Jobs\PortalAction;
use App\Jobs\WriteListingSheetRow;
use App\Models\Company;
use App\Models\ListingObject;
use App\Models\ListingPin;
use App\Models\Phone;
use App\Models\PortalAccount;
use App\Models\PortalPublication;
use App\Models\User;
use App\Notifications\PortalActionDone;
use App\Portals\Exceptions\AlreadyPublished;
use App\Portals\Exceptions\PortalRejected;
use App\Portals\Exceptions\PortalSlotBusy;
use App\Portals\ListingDraft;
use App\Portals\PhotoFetcher;
use App\Portals\Portal;
use App\Portals\PortalAccounts;
use App\Portals\PortalAccountStatus;
use App\Portals\PortalError;
use App\Portals\PortalListing;
use App\Portals\Publications;
use App\Portals\PublicationStatus;
use App\Portals\SsGe\SsGeGateway;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Support\Testing\Fakes\QueueFake;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Sheets\ListingSheetTest;
use Tests\Support\HttpSsGeGateway;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

class PublicationActionsTest extends TestCase
{
    use RefreshDatabase;

    private const AUTH_URL = 'accounts.tnet.ge/api/ka/user/auth';

    private const UUID = '0a1b2c3d-0000-4000-8000-000000000001';

    private const DRAFT_ID = '64a1b2c3d4e5f60718293a4b';

    private User $lead;

    private User $nino;

    private User $outsider;

    private ListingPin $pin;

    private QueueFake $queue;

    protected function setUp(): void
    {
        parent::setUp();
        HttpSsGeGateway::install(); // ss.ge без сборщика: логика клиента против подменённого api-gateway
        // Выгрузка в Google выключена с 15.12.2026; эти тесты проверяют её саму.
        config(['services.google_sheets.enabled' => true]);
        $this->app->instance(PhotoFetcher::class, new PhotoFetcher(fn () => ['93.184.216.34']));
        Cache::flush();
        RealEstateFake::seedPortalCodes(); // flush стёр таблицы кодов порталов
        $this->queue = Queue::fake();
        Notification::fake();

        $company = Company::factory()->create();
        $this->lead = User::factory()->teamLead($company, Direction::Rent)->create(['name' => 'Lead Levan']);
        $this->nino = User::factory()->agent($this->lead)->create(['name' => 'Agent Nino']);
        $this->outsider = User::factory()->teamLead(Company::factory()->create(), Direction::Rent)->create();
        $this->pin = $this->pinFor($this->nino);
        Phone::factory()->heldBy($this->nino)->create(['number' => '+995555000111', 'kind' => PhoneKind::Personal]);
        Phone::factory()->heldBy($this->lead)->create(['number' => '+995555000222', 'kind' => PhoneKind::Personal]);
        foreach ([$this->lead, $this->nino, $this->outsider] as $user) {
            foreach (Portal::cases() as $portal) {
                PortalAccount::factory()->portal($portal)->status(PortalAccountStatus::Ok)->create(['user_id' => $user->id]);
            }
        }
    }

    private function pinFor(User $user, string $status = ListingPin::ACTIVE): ListingPin
    {
        $object = ListingObject::factory()->create();

        return ListingPin::query()->create([
            'listing_id' => $object->listing_id, 'pin_key' => $object->object_key,
            'direction' => Direction::Rent, 'user_id' => $user->id, 'status' => $status,
            'object_id' => $object->id, 'last_activity_at' => now(),
            'closed_reason' => $status === ListingPin::ACTIVE ? null : 'released', 'closed_at' => $status === ListingPin::ACTIVE ? null : now(),
        ]);
    }

    private function service(): Publications
    {
        return app(Publications::class);
    }

    private function account(User $user, Portal $portal = Portal::MyHome): PortalAccount
    {
        return PortalAccount::query()->where('user_id', $user->id)->where('portal', $portal->value)->sole();
    }

    /** @param  array<string, mixed>  $o */
    private function draft(array $o = []): ListingDraft
    {
        return new ListingDraft(...array_replace([
            'dealType' => 'sale', 'propertyType' => 'apartment',
            'city' => 'tbilisi', 'district' => 'Vake', 'subdistrict' => '12',
            'street' => 'Chavchavadze', 'streetNumber' => '5', 'lat' => 41.7, 'lng' => 44.8,
            'areaTotal' => 80.0, 'rooms' => 3, 'bedrooms' => 2, 'floor' => 4, 'floorsTotal' => 9,
            'condition' => 'white_frame', 'buildingStatus' => 'new_building',
            'priceGel' => 100000.0, 'priceUsd' => 37000.0, 'currency' => 'USD',
            'description' => 'Nice flat', 'photoUrls' => ['https://photos.example.test/a.jpg'], 'amenitySlugs' => ['balcony'],
            'contactName' => 'Agent Nino', 'contactPhone' => '555000111',
        ], $o));
    }

    private function leadDraft(): ListingDraft
    {
        return $this->draft(['contactName' => 'Lead Levan', 'contactPhone' => '555000222']);
    }

    /** @return array<string, mixed> */
    private function fixture(string $name): array
    {
        return json_decode((string) file_get_contents(base_path("tests/Fixtures/portals/myhome/{$name}.json")), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param  array<string, mixed>  $extra */
    private function fakeMyHome(array $extra = []): void
    {
        Http::fake($extra + [
            self::AUTH_URL => Http::response($this->fixture('auth')),
            'photos.example.test/*' => Http::response('JPEGBYTES', 200, ['Content-Type' => 'image/jpeg']),
            'static-api-statements.tnet.ge/v1/files/upload-image' => Http::response($this->fixture('upload')),
            'api-statements.tnet.ge/v1/statements/create' => Http::response($this->fixture('create')),
            'api-statements.tnet.ge/v1/statements/drafts/create' => Http::response($this->fixture('draft-create')),
            'api-statements.tnet.ge/v1/statements/drafts/update/*' => Http::response($this->fixture('draft-update')),
            'api-statements.tnet.ge/v1/statements/drafts/delete/*' => Http::response($this->fixture('draft-delete')),
            'api-statements.tnet.ge/v1/statements/edit/*' => Http::response($this->fixture('edit')),
            'api-statements.tnet.ge/v1/statements/update/*' => Http::response($this->fixture('update')),
            'api-statements.tnet.ge/v1/locations/cities' => Http::response($this->fixture('cities')),
            'api-statements.tnet.ge/v1/users/statements*' => Http::response($this->fixture('cabinet-list')),
        ]);
    }

    /** @param  array<string, mixed>  $patch */
    private function editWith(array $patch): array
    {
        $edit = $this->fixture('edit');
        $edit['data']['statement'] = array_replace($edit['data']['statement'], $patch);

        return $edit;
    }

    /** Выполнить последнее поставленное задание так, как его выполнит воркер. */
    private function runLastJob(): PortalAction
    {
        $job = $this->queue->pushed(PortalAction::class)->last();
        $this->assertInstanceOf(PortalAction::class, $job);
        app()->call([$job, 'handle']);

        return $job;
    }

    /** Строка в нужном состоянии, без задания (как после прошлых действий). */
    private function row(User $author, PublicationStatus $status, array $attributes = []): PortalPublication
    {
        $draft = $author->is($this->lead) ? $this->leadDraft() : $this->draft();

        return PortalPublication::query()->create($attributes + [
            'listing_pin_id' => $this->pin->id,
            'user_id' => $author->id,
            'portal_account_id' => $this->account($author)->id,
            'portal' => Portal::MyHome,
            'status' => $status,
            'contact_name' => $draft->contactName,
            'contact_phone' => $draft->contactPhone,
            'payload' => $draft->toArray(),
            'draft_id' => $status === PublicationStatus::Draft ? self::DRAFT_ID : null,
            'external_id' => $status === PublicationStatus::Published ? self::UUID : null,
        ]);
    }

    private function portalState(array $fields = [], string $status = 'active', int $photoCount = 1): array
    {
        return (new PortalListing($status, $fields + ['priceUsd' => 37000.0, 'currency' => 'USD', 'description' => 'Nice flat', 'rooms' => 3], $photoCount, '26700001', null))->toArray();
    }

    // --- Данные ---

    public function test_listing_draft_round_trips_through_payload_column(): void
    {
        $draft = $this->draft(['lat' => null, 'district' => null, 'areaTotal' => 75.0, 'priceGel' => null]);
        $row = $this->row($this->nino, PublicationStatus::Draft, ['payload' => $draft->toArray()]);

        $this->assertEquals($draft, ListingDraft::fromArray($row->fresh()->payload));
        $this->assertSame(75.0, ListingDraft::fromArray($row->fresh()->payload)->areaTotal);
    }

    public function test_portal_listing_round_trips_through_portal_state(): void
    {
        $listing = new PortalListing('moderation', ['priceGel' => 2200.0, 'rooms' => 2], 4, '26700001', 'https://www.myhome.ge/pr/26700001/');
        $row = $this->row($this->nino, PublicationStatus::Published, ['portal_state' => $listing->toArray()]);

        $this->assertEquals($listing, PortalListing::fromArray($row->fresh()->portal_state));
    }

    // --- Права и учётка ---

    public function test_outsider_and_closed_pin_are_forbidden(): void
    {
        $row = $this->row($this->nino, PublicationStatus::Draft);
        $calls = [
            fn () => $this->service()->saveDraft($this->pin, $this->outsider, Portal::MyHome, $this->draft()),
            fn () => $this->service()->publish($row, $this->outsider),
            fn () => $this->service()->pull($row, $this->outsider),
            fn () => $this->service()->pushOurs($row, $this->outsider),
            fn () => $this->service()->acceptPortal($row, $this->outsider, ['rooms']),
            fn () => $this->service()->editOurs($row, $this->outsider, $this->draft()),
            fn () => $this->service()->discardDraft($row, $this->outsider),
        ];
        foreach ($calls as $n => $call) {
            try {
                $call();
                $this->fail("CrmForbidden expected for call {$n}");
            } catch (CrmForbidden) {
            }
        }

        $closed = $this->pinFor($this->nino, ListingPin::CLOSED);
        $this->expectException(CrmForbidden::class);
        $this->service()->saveDraft($closed, $this->nino, Portal::MyHome, $this->draft());
    }

    public function test_new_draft_uses_the_account_of_the_user_who_clicked(): void
    {
        $row = $this->service()->saveDraft($this->pin, $this->lead, Portal::MyHome, $this->leadDraft());

        $this->assertSame($this->account($this->lead)->id, $row->portal_account_id);
        $this->assertSame($this->lead->id, $row->user_id);
        $this->assertSame(PublicationStatus::Queued, $row->status);
        $this->assertSame(PortalAction::SAVE_DRAFT, $row->action);
        Queue::assertPushed(PortalAction::class, fn (PortalAction $job): bool => $job->publicationId === $row->id
            && $job->action === PortalAction::SAVE_DRAFT && $job->userId === $this->lead->id);
    }

    public function test_new_draft_built_for_another_person_is_a_programming_error(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->service()->saveDraft($this->pin, $this->lead, Portal::MyHome, $this->draft());
    }

    public function test_existing_row_acts_with_its_own_account_and_journals_who_clicked(): void
    {
        $row = $this->row($this->nino, PublicationStatus::Draft);
        $this->fakeMyHome();

        // Тимлид публикует черновик агента: аккаунт — агента, в журнале — тимлид.
        $this->service()->publish($row, $this->lead);
        $this->runLastJob();

        $row->refresh();
        $this->assertSame($this->account($this->nino)->id, $row->portal_account_id);
        $this->assertSame(PublicationStatus::Published, $row->status);
        $published = Activity::query()->where('event', Journal::PORTAL_PUBLISHED)->sole();
        $this->assertSame($this->lead->id, $published->causer_id);
        // Вход — учёткой агента (её логин), не тимлида.
        Http::assertSent(fn (Request $r) => str_contains($r->url(), self::AUTH_URL) && $r['Email'] === $this->account($this->nino)->login);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), self::AUTH_URL) && $r['Email'] === $this->account($this->lead)->login);
    }

    public function test_resave_by_lead_keeps_the_contact_of_the_row(): void
    {
        $row = $this->row($this->nino, PublicationStatus::Draft);

        // Форма тимлида собрана для него (его контакт), но строка — агента: контакт остаётся агентский.
        $this->service()->saveDraft($this->pin, $this->lead, Portal::MyHome, new ListingDraft(...array_replace($this->leadDraft()->toArray(), ['description' => 'Edited by lead'])));

        $row->refresh();
        $this->assertSame('Edited by lead', $row->payload['description']);
        $this->assertSame('555000111', $row->payload['contactPhone']);
        $this->assertSame('Agent Nino', $row->payload['contactName']);
        $this->assertSame($this->account($this->nino)->id, $row->portal_account_id);
        $this->assertSame(1, PortalPublication::query()->count());
    }

    public function test_cleared_account_of_the_author_refuses_with_text_not_500(): void
    {
        $row = $this->row($this->nino, PublicationStatus::Published);
        app(PortalAccounts::class)->clear($this->account($this->nino), $this->nino);

        foreach ([
            fn () => $this->service()->pull($row->fresh(), $this->lead),
            fn () => $this->service()->pushOurs($row->fresh(), $this->lead),
        ] as $call) {
            try {
                $call();
                $this->fail('PortalRejected expected');
            } catch (PortalRejected $e) {
                $this->assertStringContainsString('Agent Nino', $e->getMessage());
                $this->assertStringContainsString('MyHome', $e->getMessage());
            }
        }
        Queue::assertNotPushed(PortalAction::class); // ушла только очистка копии учётки на сайте Real Estate
        $this->assertNull($row->fresh()->action);
    }

    public function test_account_cleared_after_dispatch_is_an_error_in_the_card_not_a_crash(): void
    {
        $row = $this->row($this->nino, PublicationStatus::Published);
        $this->service()->pull($row, $this->nino);
        app(PortalAccounts::class)->clear($this->account($this->nino), $this->nino);
        Http::fake();

        $this->runLastJob();

        $row->refresh();
        Http::assertNothingSent();
        $this->assertNull($row->action);
        $this->assertSame(PublicationStatus::Published, $row->status);
        $this->assertStringContainsString('Agent Nino', (string) $row->error);
    }

    // --- Замок «уже выполняется» и очередь ---

    public function test_second_action_while_one_runs_is_refused(): void
    {
        $row = $this->row($this->nino, PublicationStatus::Published, ['portal_state' => $this->portalState()]);
        $this->service()->pull($row, $this->nino);

        foreach ([
            fn () => $this->service()->pull($row->fresh(), $this->nino),
            fn () => $this->service()->pushOurs($row->fresh(), $this->lead),
            fn () => $this->service()->acceptPortal($row->fresh(), $this->nino, ['rooms']),
            fn () => $this->service()->editOurs($row->fresh(), $this->nino, $this->draft()),
        ] as $call) {
            try {
                $call();
                $this->fail('PortalRejected expected');
            } catch (PortalRejected $e) {
                $this->assertSame(__('gshome.portals.action.busy'), $e->getMessage());
            }
        }
        Queue::assertPushed(PortalAction::class, 1);
    }

    public function test_stale_object_cannot_claim_a_busy_row(): void
    {
        // Двойное нажатие: обе формы держат одну и ту же модель без action; второй захват должен упереться в базу.
        $row = $this->row($this->nino, PublicationStatus::Published);
        $stale = PortalPublication::query()->findOrFail($row->id);
        $this->service()->pull($row, $this->nino);

        $this->expectException(PortalRejected::class);
        $this->service()->pull($stale, $this->nino);
    }

    public function test_save_draft_twice_is_refused_while_first_runs(): void
    {
        $this->service()->saveDraft($this->pin, $this->nino, Portal::MyHome, $this->draft());

        $this->expectException(PortalRejected::class);
        $this->service()->saveDraft($this->pin, $this->nino, Portal::MyHome, $this->draft());
    }

    public function test_jobs_of_one_account_do_not_overlap(): void
    {
        $row = $this->row($this->nino, PublicationStatus::Published);
        $job = new PortalAction($row->id, PortalAction::PULL, $this->nino->id);

        $middleware = collect($job->middleware())->first(fn ($m) => $m instanceof WithoutOverlapping);
        $this->assertInstanceOf(WithoutOverlapping::class, $middleware);
        $this->assertSame('portal-account:'.$row->portal_account_id, $middleware->key);
        $this->assertGreaterThan($job->timeout, $middleware->expiresAfter);
        $this->assertLessThan(config('queue.connections.redis-portals.retry_after'), $middleware->expiresAfter);
        $this->assertGreaterThan(0, $middleware->releaseAfter);
        $this->assertSame('portals', $job->queue);
        $this->assertSame(config('queue.portals_connection'), $job->connection);
        $this->assertSame(1200, $job->timeout); // ss.ge через сборщика: очередь, вход, фото — до 20 мин
        $this->assertSame(1, $job->maxExceptions);
        $this->assertTrue($job->failOnTimeout);
    }

    // --- Жизненный цикл ---

    public function test_save_draft_reuses_failed_or_removed_row(): void
    {
        $failed = $this->row($this->nino, PublicationStatus::Failed, ['error' => 'boom']);

        $row = $this->service()->saveDraft($this->pin, $this->lead, Portal::MyHome, $this->leadDraft());

        $this->assertSame($failed->id, $row->id);
        $this->assertSame(1, PortalPublication::query()->count());
        $this->assertSame(PublicationStatus::Queued, $row->status);
        $this->assertNull($row->error);
        $this->assertSame($this->account($this->lead)->id, $row->portal_account_id);
        $this->assertSame('555000222', $row->contact_phone);
    }

    public function test_save_draft_reuses_removed_row_and_clears_old_portal_data(): void
    {
        $removed = $this->row($this->nino, PublicationStatus::Removed, [
            'external_id' => 'old-uuid', 'external_number' => '1', 'external_url' => 'https://x.test', 'diff' => ['rooms' => ['ours' => 1, 'portal' => 2]],
        ]);

        $row = $this->service()->saveDraft($this->pin, $this->nino, Portal::MyHome, $this->draft());

        $this->assertSame($removed->id, $row->id);
        $this->assertNull($row->external_id);
        $this->assertNull($row->external_number);
        $this->assertNull($row->diff);
    }

    public function test_save_draft_on_published_row_is_refused(): void
    {
        $this->row($this->nino, PublicationStatus::Published);

        $this->expectException(AlreadyPublished::class);
        $this->service()->saveDraft($this->pin, $this->nino, Portal::MyHome, $this->draft());
    }

    public function test_save_draft_job_creates_draft_and_never_publishes(): void
    {
        $this->fakeMyHome();
        $row = $this->service()->saveDraft($this->pin, $this->nino, Portal::MyHome, $this->draft());

        $this->runLastJob();

        $row->refresh();
        $this->assertSame(PublicationStatus::Draft, $row->status);
        $this->assertSame(self::DRAFT_ID, $row->draft_id);
        $this->assertNull($row->action);
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), 'v1/statements/create'));
        $this->assertSame(1, Activity::query()->where('event', Journal::PORTAL_DRAFT_SAVED)->where('causer_id', $this->nino->id)->count());
        Notification::assertSentTo($this->nino, PortalActionDone::class, fn (PortalActionDone $n): bool => $n->action === PortalAction::SAVE_DRAFT && $n->error === null);
    }

    public function test_resave_updates_the_same_portal_draft(): void
    {
        $this->fakeMyHome();
        $row = $this->row($this->nino, PublicationStatus::Draft);

        $this->service()->saveDraft($this->pin, $this->nino, Portal::MyHome, $this->draft(['description' => 'v2']));
        $this->runLastJob();

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'drafts/update/'.self::DRAFT_ID));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'drafts/create'));
        $this->assertSame(PublicationStatus::Draft, $row->fresh()->status);
    }

    /** Решение 21.12: MyHome без черновика публикуется сразу одним create, черновик на портале не создаётся. */
    public function test_myhome_publish_without_draft_creates_the_listing_directly(): void
    {
        $this->fakeMyHome();
        $row = $this->row($this->nino, PublicationStatus::Failed, ['error' => 'first save failed']);

        $this->service()->publish($row, $this->nino);
        $this->runLastJob();

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'statements/drafts/'));
        $this->assertCount(1, Http::recorded(fn (Request $r) => str_ends_with($r->url(), 'v1/statements/create')));

        $row->refresh();
        $this->assertSame(PublicationStatus::Published, $row->status);
        $this->assertSame(self::UUID, $row->external_id);
        $this->assertNull($row->draft_id);
        $this->assertNotNull($row->external_number);
        $this->assertNotNull($row->published_at);
        $this->assertNull($row->action);
        $this->assertNull($row->error);
    }

    /** Шкала хода: при захвате — «в очереди», дальше задание доводит до «объявление»; успех шкалу не показывает. */
    public function test_publish_walks_the_stages(): void
    {
        $this->fakeMyHome();
        $row = $this->row($this->nino, PublicationStatus::Failed, ['error' => 'first save failed', 'stage' => 'photos']);

        $this->service()->publish($row, $this->nino);
        $this->assertSame(PortalPublication::STAGE_QUEUED, $row->fresh()->stage);

        $this->runLastJob();
        $this->assertContains($row->fresh()->stage, [PortalPublication::STAGE_CREATE, PortalPublication::STAGE_PAY]);
        $this->assertSame(PublicationStatus::Published, $row->fresh()->status);
    }

    public function test_publish_from_existing_draft_does_not_create_another_draft(): void
    {
        $this->fakeMyHome();
        $row = $this->row($this->nino, PublicationStatus::Draft);

        $this->service()->publish($row, $this->nino);
        $this->runLastJob();

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'drafts/create'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'drafts/delete/'.self::DRAFT_ID));
        $this->assertSame(PublicationStatus::Published, $row->fresh()->status);
    }

    public function test_successful_publish_queues_the_sheet_row_for_a_company_with_a_sheet(): void
    {
        // Спека 09.12 Google Sheets: после «опубликовано» (номер и ссылка уже в строке) — задание записи в таблицу.
        ListingSheetTest::fakeCredentials();
        $this->nino->company?->update(['google_spreadsheet_id' => '1AbCsheet']);
        $this->fakeMyHome();
        $row = $this->row($this->nino, PublicationStatus::Draft);

        $this->service()->publish($row, $this->nino);
        $this->runLastJob();

        $this->assertSame(PublicationStatus::Published, $row->fresh()->status);
        $this->queue->assertPushed(WriteListingSheetRow::class, fn (WriteListingSheetRow $j): bool => $j->publicationId === $row->id);
    }

    public function test_publish_with_failed_cabinet_read_still_queues_the_sheet_row(): void
    {
        // create прошёл, чтение кабинета упало (refresh глотает ошибку): строка published — значит и в таблицу.
        ListingSheetTest::fakeCredentials();
        $this->nino->company?->update(['google_spreadsheet_id' => '1AbCsheet']);
        $this->fakeMyHome(['api-statements.tnet.ge/v1/users/statements*' => Http::response(['message' => 'Unauthenticated.'], 401)]);
        $row = $this->row($this->nino, PublicationStatus::Draft);

        $this->service()->publish($row, $this->nino);
        $this->runLastJob();

        $this->assertSame(PublicationStatus::Published, $row->fresh()->status);
        $this->queue->assertPushed(WriteListingSheetRow::class, fn (WriteListingSheetRow $j): bool => $j->publicationId === $row->id);
    }

    public function test_unknown_found_live_by_pull_queues_the_sheet_row(): void
    {
        ListingSheetTest::fakeCredentials();
        $this->nino->company?->update(['google_spreadsheet_id' => '1AbCsheet']);
        $this->fakeMyHome();
        $row = $this->row($this->nino, PublicationStatus::Unknown, ['external_id' => self::UUID, 'error' => 'Outcome unknown']);

        $this->service()->pull($row, $this->lead);
        $this->runLastJob();

        $this->assertSame(PublicationStatus::Published, $row->fresh()->status);
        $this->queue->assertPushed(WriteListingSheetRow::class, fn (WriteListingSheetRow $j): bool => $j->publicationId === $row->id);
    }

    public function test_publish_job_killed_after_the_listing_went_live_still_queues_the_sheet_row(): void
    {
        ListingSheetTest::fakeCredentials();
        $this->nino->company?->update(['google_spreadsheet_id' => '1AbCsheet']);
        $row = $this->row($this->nino, PublicationStatus::Draft);
        $this->service()->publish($row, $this->nino);
        $job = $this->queue->pushed(PortalAction::class)->last();
        // markPublished прошёл, потом воркер убит на чтении кабинета.
        $row->refresh()->forceFill(['status' => PublicationStatus::Published, 'external_id' => self::UUID, 'published_at' => now()])->save();

        $job->failed(new RuntimeException('killed'));

        $this->assertSame(PublicationStatus::Published, $row->fresh()->status);
        $this->queue->assertPushed(WriteListingSheetRow::class, fn (WriteListingSheetRow $j): bool => $j->publicationId === $row->id);
    }

    public function test_publish_whose_cabinet_read_crashes_still_queues_the_sheet_row(): void
    {
        // Повторное ревью #27: не PortalException после markPublished — finally снимает action, failed() уже не поможет.
        ListingSheetTest::fakeCredentials();
        $this->nino->company?->update(['google_spreadsheet_id' => '1AbCsheet']);
        $this->fakeMyHome();
        $row = $this->row($this->nino, PublicationStatus::Draft);
        $this->service()->publish($row, $this->nino);
        $publications = \Mockery::mock(app(Publications::class));
        $publications->shouldReceive('pulled')->andThrow(new \TypeError('unexpected cabinet field'));
        $this->app->instance(Publications::class, $publications);

        try {
            $this->runLastJob();
        } catch (\TypeError) {
        }

        $this->assertSame(PublicationStatus::Published, $row->fresh()->status);
        $this->queue->assertPushed(WriteListingSheetRow::class, fn (WriteListingSheetRow $j): bool => $j->publicationId === $row->id);
    }

    public function test_success_notice_without_listing_id_does_not_print_an_empty_id(): void
    {
        $data = (new PortalActionDone(999999, PortalAction::PUBLISH, null))->toDatabase($this->nino);

        $this->assertStringNotContainsString(
            trim(Str::before(__('gshome.portals.action.done.publish_ids', ['id' => '@@'], $this->nino->locale->value), '@@')),
            (string) ($data['body'] ?? ''),
        );
    }

    public function test_publish_without_company_sheet_queues_nothing_for_sheets(): void
    {
        ListingSheetTest::fakeCredentials();
        $this->fakeMyHome();
        $row = $this->row($this->nino, PublicationStatus::Draft);

        $this->service()->publish($row, $this->nino);
        $this->runLastJob();

        $this->assertSame(PublicationStatus::Published, $row->fresh()->status);
        $this->queue->assertNotPushed(WriteListingSheetRow::class);
    }

    public function test_publish_refused_from_published(): void
    {
        $row = $this->row($this->nino, PublicationStatus::Published);

        $this->expectException(PortalRejected::class);
        $this->service()->publish($row, $this->nino);
    }

    public function test_pull_stores_state_diff_and_number(): void
    {
        $this->fakeMyHome(['api-statements.tnet.ge/v1/statements/edit/*' => Http::response($this->editWith(['total_price' => 2200, 'currency_id' => 1, 'room_type_id' => '3']))]);
        $row = $this->row($this->nino, PublicationStatus::Published);

        $this->service()->pull($row, $this->lead);
        $this->runLastJob();

        $row->refresh();
        $this->assertNotNull($row->synced_at);
        $this->assertSame('active', $row->portal_state['status']);
        $this->assertArrayHasKey('description', $row->diff);
        $this->assertSame(['ours' => 'Nice flat', 'portal' => 'old comment'], $row->diff['description']);
        $this->assertArrayNotHasKey('status', $row->diff);
        $this->assertSame(PublicationStatus::Published, $row->status);
        $this->assertSame(1, Activity::query()->where('event', Journal::PORTAL_PULLED)->where('causer_id', $this->lead->id)->count());
        $this->assertStringNotContainsString('token', strtolower(json_encode($row->portal_state, JSON_THROW_ON_ERROR)));
    }

    public function test_pull_removed_on_portal_frees_the_slot(): void
    {
        $this->fakeMyHome(['api-statements.tnet.ge/v1/statements/edit/*' => Http::response($this->editWith(['deleted_at' => '2026-11-29 10:00:00'])),
            // в списке кабинета записи нет — статус по edit
            'api-statements.tnet.ge/v1/users/statements*' => Http::response(['result' => true, 'data' => ['data' => []]])]);
        $row = $this->row($this->nino, PublicationStatus::Published);

        $this->service()->pull($row, $this->nino);
        $this->runLastJob();

        $row->refresh();
        $this->assertSame(PublicationStatus::Removed, $row->status);
        $this->assertSame('removed', $row->portal_state['status']);
        $this->assertSame(1, Activity::query()->where('event', Journal::PORTAL_REMOVED)->count());
        // Слот свободен: новый черновик идёт на ту же строку.
        $this->assertSame($row->id, $this->service()->saveDraft($this->pin, $this->nino, Portal::MyHome, $this->draft())->id);
    }

    public function test_pull_404_is_removed_when_the_login_is_the_same(): void
    {
        $this->fakeMyHome(['api-statements.tnet.ge/v1/statements/edit/*' => Http::response(['result' => false], 404)]);
        // Тот же логин, записанный иначе (регистр, пробелы), — тот же кабинет.
        $row = $this->row($this->nino, PublicationStatus::Published, ['account_login' => '  '.strtoupper((string) $this->account($this->nino)->login).' ']);

        $this->service()->pull($row, $this->nino);
        $this->runLastJob();

        $row->refresh();
        $this->assertSame(PublicationStatus::Removed, $row->status);
        $this->assertSame('removed', $row->portal_state['status']);
    }

    public function test_pull_404_with_a_different_login_is_an_error_not_removal(): void
    {
        // Логин сменили, пока задание стояло в очереди: проверку accountOf оно прошло бы только с прежним логином,
        // поэтому здесь — прямо через задание со строкой без проверки (имитация гонки) и через loginMatches.
        $this->fakeMyHome(['api-statements.tnet.ge/v1/statements/edit/*' => Http::response(['result' => false], 404)]);
        $row = $this->row($this->nino, PublicationStatus::Published, ['account_login' => 'old-login@example.test']);

        $this->assertFalse($this->service()->loginMatches($row));
        try {
            $this->service()->pull($row, $this->nino);
            $this->fail('PortalRejected expected');
        } catch (PortalRejected $e) {
            $this->assertSame(__('gshome.portals.action.account_changed', ['name' => 'Agent Nino', 'portal' => 'MyHome']), $e->getMessage());
        }
        $this->assertSame(PublicationStatus::Published, $row->fresh()->status);
    }

    public function test_pull_404_on_a_row_without_login_snapshot_is_an_error_not_removal(): void
    {
        $this->fakeMyHome(['api-statements.tnet.ge/v1/statements/edit/*' => Http::response(['result' => false], 404)]);
        $row = $this->row($this->nino, PublicationStatus::Published); // старая строка: логин неизвестен

        $this->service()->pull($row, $this->nino);
        $this->runLastJob();

        $row->refresh();
        $this->assertSame(PublicationStatus::Published, $row->status);
        $this->assertSame(__('gshome.portals.action.not_found', ['portal' => 'MyHome']), $row->error);
        $this->assertSame(0, Activity::query()->where('event', Journal::PORTAL_REMOVED)->count());
    }

    public function test_actions_refuse_after_the_account_login_changed(): void
    {
        $account = $this->account($this->nino);
        $published = $this->row($this->nino, PublicationStatus::Published, ['account_login' => $account->login]);
        // Агент сменил логин на «Мои порталы»: другой кабинет.
        app(PortalAccounts::class)->save($this->nino, Portal::MyHome, 'other-login@example.test', null, $this->nino);
        $account->refresh()->forceFill(['status' => PortalAccountStatus::Ok])->save();
        Queue::fake();

        $expected = __('gshome.portals.action.account_changed', ['name' => 'Agent Nino', 'portal' => 'MyHome']);
        foreach ([
            fn () => $this->service()->pull($published->fresh(), $this->nino),
            fn () => $this->service()->pushOurs($published->fresh(), $this->nino),
        ] as $n => $call) {
            try {
                $call();
                $this->fail("PortalRejected expected for call {$n}");
            } catch (PortalRejected $e) {
                $this->assertSame($expected, $e->getMessage());
            }
        }
        $published->forceDelete();

        $draft = $this->row($this->nino, PublicationStatus::Draft, ['account_login' => 'previous-login@example.test']);
        foreach ([
            fn () => $this->service()->publish($draft->fresh(), $this->nino),
            fn () => $this->service()->discardDraft($draft->fresh(), $this->nino),
            fn () => $this->service()->saveDraft($this->pin, $this->nino, Portal::MyHome, $this->draft()),
        ] as $n => $call) {
            try {
                $call();
                $this->fail("PortalRejected expected for draft call {$n}");
            } catch (PortalRejected $e) {
                $this->assertSame($expected, $e->getMessage());
            }
        }
        Queue::assertNothingPushed();
    }

    public function test_job_refuses_when_the_login_changed_after_the_claim(): void
    {
        Http::fake();
        $account = $this->account($this->nino);
        $row = $this->row($this->nino, PublicationStatus::Published, ['account_login' => $account->login, 'action' => PortalAction::PULL]);
        $account->forceFill(['login' => 'other-login@example.test'])->save();

        app()->call([new PortalAction($row->id, PortalAction::PULL, $this->nino->id), 'handle']);

        Http::assertNothingSent();
        $row->refresh();
        $this->assertSame(PublicationStatus::Published, $row->status);
        $this->assertStringContainsString('изменена', (string) $row->error);
        $this->assertNull($row->action);
    }

    public function test_password_reentry_with_the_same_login_keeps_rows_actionable(): void
    {
        // Повторный ввод пароля (например, после auth_failed) — тот же кабинет: строки не запираются.
        $account = $this->account($this->nino);
        $row = $this->row($this->nino, PublicationStatus::Published, ['account_login' => $account->login]);
        $before = $account->credentials_version;
        app(PortalAccounts::class)->save($this->nino, Portal::MyHome, (string) $account->login, 'new-password', $this->nino);
        $account->refresh()->forceFill(['status' => PortalAccountStatus::Ok])->save();
        $this->assertGreaterThan($before, $account->credentials_version); // токен сменится, а строка — нет

        $this->service()->pull($row->fresh(), $this->nino);

        Queue::assertPushed(PortalAction::class, 1);
    }

    public function test_failed_row_with_an_old_login_is_recovered_by_a_new_draft(): void
    {
        $account = $this->account($this->nino);
        $row = $this->row($this->nino, PublicationStatus::Failed, ['account_login' => 'previous-login@example.test']);

        $saved = $this->service()->saveDraft($this->pin, $this->nino, Portal::MyHome, $this->draft());

        $this->assertSame($row->id, $saved->id);
        $this->assertSame($account->login, $saved->fresh()->account_login);
    }

    public function test_login_is_snapshotted_on_new_rows_and_filled_on_old_ones(): void
    {
        $this->fakeMyHome();
        $login = $this->account($this->nino)->login;

        $new = $this->service()->saveDraft($this->pin, $this->nino, Portal::MyHome, $this->draft());
        $this->assertSame($login, $new->fresh()->account_login);
        $new->forceDelete();

        $old = $this->row($this->nino, PublicationStatus::Draft); // строка до миграции: null
        $this->assertNull($old->account_login);
        $this->service()->publish($old, $this->nino);
        $this->runLastJob();
        $this->assertSame($login, $old->fresh()->account_login);
    }

    public function test_pull_moderation_keeps_our_status(): void
    {
        $this->fakeMyHome(['api-statements.tnet.ge/v1/statements/edit/*' => Http::response($this->editWith(['is_active' => false])),
            // в списке кабинета записи нет — статус по edit
            'api-statements.tnet.ge/v1/users/statements*' => Http::response(['result' => true, 'data' => ['data' => []]])]);
        $row = $this->row($this->nino, PublicationStatus::Published);

        $this->service()->pull($row, $this->nino);
        $this->runLastJob();

        $row->refresh();
        $this->assertSame(PublicationStatus::Published, $row->status);
        $this->assertSame('moderation', $row->portal_state['status']);
    }

    public function test_pull_without_external_id_is_refused(): void
    {
        $row = $this->row($this->nino, PublicationStatus::Draft);

        $this->expectException(PortalRejected::class);
        $this->service()->pull($row, $this->nino);
    }

    public function test_push_sends_our_copy_and_refreshes_state(): void
    {
        $this->fakeMyHome();
        $row = $this->row($this->nino, PublicationStatus::Published, ['diff' => ['rooms' => ['ours' => 3, 'portal' => 2]]]);

        $this->service()->pushOurs($row, $this->nino);
        $this->runLastJob();

        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && str_contains($r->url(), 'statements/update/'.self::UUID));
        $row->refresh();
        $this->assertSame(PublicationStatus::Published, $row->status);
        $this->assertNotNull($row->portal_state);
        $this->assertNotNull($row->synced_at);
        $this->assertSame(1, Activity::query()->where('event', Journal::PORTAL_PUSHED)->count());
    }

    public function test_discard_draft_deletes_it_on_portal_and_frees_the_slot(): void
    {
        $this->fakeMyHome();
        $row = $this->row($this->nino, PublicationStatus::Draft);

        $this->service()->discardDraft($row, $this->lead);
        $this->runLastJob();

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'drafts/delete/'.self::DRAFT_ID));
        $row->refresh();
        $this->assertSame(PublicationStatus::Removed, $row->status);
        $this->assertNull($row->draft_id);
        $this->assertSame(1, Activity::query()->where('event', Journal::PORTAL_DRAFT_DELETED)->where('causer_id', $this->lead->id)->count());
    }

    public function test_discard_refused_for_published(): void
    {
        $row = $this->row($this->nino, PublicationStatus::Published);

        $this->expectException(PortalRejected::class);
        $this->service()->discardDraft($row, $this->nino);
    }

    // --- Синхронные: без портала ---

    public function test_accept_portal_changes_only_selected_scalar_fields(): void
    {
        Http::fake();
        $row = $this->row($this->nino, PublicationStatus::Published, [
            'portal_state' => $this->portalState(['priceUsd' => 39000.0, 'rooms' => 4, 'description' => 'Portal text'], photoCount: 5),
        ]);
        $before = ListingDraft::fromArray($row->payload);

        $this->service()->acceptPortal($row, $this->lead, ['priceUsd']);

        $after = ListingDraft::fromArray($row->fresh()->payload);
        $this->assertSame(39000.0, $after->priceUsd);
        $this->assertSame(3, $after->rooms);
        $this->assertSame('Nice flat', $after->description);
        $this->assertSame($before->photoUrls, $after->photoUrls);
        $this->assertSame($before->street, $after->street);
        $this->assertSame($before->lat, $after->lat);
        $this->assertSame($before->contactPhone, $after->contactPhone);
        // Diff пересчитан: цена сошлась, комнаты и описание — нет, фото только сравниваются.
        $diff = $row->fresh()->diff;
        $this->assertArrayNotHasKey('priceUsd', $diff);
        $this->assertArrayHasKey('rooms', $diff);
        $this->assertArrayHasKey('photoCount', $diff);
        Http::assertNothingSent();
        Queue::assertNothingPushed();
        $this->assertSame(1, Activity::query()->where('event', Journal::PORTAL_ACCEPTED)->where('causer_id', $this->lead->id)->count());
    }

    public function test_accept_photo_count_or_unknown_field_is_refused(): void
    {
        $row = $this->row($this->nino, PublicationStatus::Published, ['portal_state' => $this->portalState()]);

        $this->expectException(\InvalidArgumentException::class);
        $this->service()->acceptPortal($row, $this->nino, ['photoCount']);
    }

    public function test_accept_without_pulled_state_is_refused(): void
    {
        $row = $this->row($this->nino, PublicationStatus::Published);

        $this->expectException(PortalRejected::class);
        $this->service()->acceptPortal($row, $this->nino, ['rooms']);
    }

    public function test_edit_ours_marks_not_sent_by_recomputing_diff_against_portal_state(): void
    {
        Http::fake();
        $row = $this->row($this->nino, PublicationStatus::Published, ['portal_state' => $this->portalState(), 'diff' => []]);

        // Тимлид правит копию агента своей формой: контакт строки не меняется.
        $this->service()->editOurs($row, $this->lead, new ListingDraft(...array_replace($this->leadDraft()->toArray(), ['priceUsd' => 41000.0])));

        $row->refresh();
        $this->assertSame(41000.0, ListingDraft::fromArray($row->payload)->priceUsd);
        $this->assertSame('555000111', $row->payload['contactPhone']);
        $this->assertEquals(['ours' => 41000, 'portal' => 37000], $row->diff['priceUsd']); // jsonb отдаёт 41000.0 как 41000
        $this->assertSame(PublicationStatus::Published, $row->status);
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    // --- Ошибки по таксономии и уведомления ---

    public function test_auth_failed_marks_account_and_notifies_agent_keeping_status(): void
    {
        $this->fakeMyHome([self::AUTH_URL => Http::response(['message' => 'bad'], 401)]);
        $row = $this->row($this->nino, PublicationStatus::Draft);

        $this->service()->publish($row, $this->lead);
        $this->runLastJob();

        $row->refresh();
        $this->assertSame(PublicationStatus::Draft, $row->status);
        $this->assertNull($row->action);
        $this->assertNotNull($row->error);
        $this->assertSame(PortalAccountStatus::AuthFailed, $this->account($this->nino)->status);
        Notification::assertSentTo($this->nino, PortalActionDone::class, fn (PortalActionDone $n): bool => $n->error !== null);
        Notification::assertSentTo($this->lead, PortalActionDone::class, fn (PortalActionDone $n): bool => $n->error !== null);
    }

    public function test_first_save_failure_ends_in_failed_not_queued(): void
    {
        $this->fakeMyHome([self::AUTH_URL => Http::response(['message' => 'bad'], 401)]);
        $row = $this->service()->saveDraft($this->pin, $this->nino, Portal::MyHome, $this->draft());

        $this->runLastJob();

        $this->assertSame(PublicationStatus::Failed, $row->fresh()->status);
        $this->assertNull($row->fresh()->action);
    }

    public function test_publish_outcome_unknown_becomes_unknown(): void
    {
        $this->fakeMyHome(['api-statements.tnet.ge/v1/statements/create' => Http::response('oops', 502)]);
        $row = $this->row($this->nino, PublicationStatus::Draft);

        $this->service()->publish($row, $this->nino);
        $this->runLastJob();

        $row->refresh();
        $this->assertSame(PublicationStatus::Unknown, $row->status);
        $this->assertNull($row->action);
        Notification::assertSentTo($this->nino, PortalActionDone::class, fn (PortalActionDone $n): bool => $n->error !== null);
    }

    public function test_publish_survives_auth_failure_on_cabinet_list_after_create(): void
    {
        // create прошёл, а список кабинета дважды отвечает 401 (C1): объявление не теряется, учётка не «вход не удался».
        $this->fakeMyHome(['api-statements.tnet.ge/v1/users/statements*' => Http::response(['message' => 'Unauthenticated.'], 401)]);
        $row = $this->row($this->nino, PublicationStatus::Draft);

        $this->service()->publish($row, $this->nino);
        $this->runLastJob();

        $row->refresh();
        $this->assertSame(PublicationStatus::Published, $row->status);
        $this->assertSame(self::UUID, $row->external_id);
        $this->assertNull($row->draft_id);
        $this->assertNull($row->action);
        $this->assertSame(PortalAccountStatus::Ok, $this->account($this->nino)->status);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'drafts/delete/'.self::DRAFT_ID));
    }

    public function test_publish_rejected_keeps_the_draft(): void
    {
        $this->fakeMyHome(['api-statements.tnet.ge/v1/statements/create' => Http::response($this->fixture('errors-422'), 422)]);
        $row = $this->row($this->nino, PublicationStatus::Draft);

        $this->service()->publish($row, $this->nino);
        $this->runLastJob();

        $row->refresh();
        $this->assertSame(PublicationStatus::Draft, $row->status);
        $this->assertSame(self::DRAFT_ID, $row->draft_id);
        $this->assertNotNull($row->error);
        $this->assertNull($row->action);
        $this->assertSame(1, Activity::query()->where('event', Journal::PORTAL_PUBLISH_FAILED)->count());
    }

    public function test_job_ignores_row_whose_action_was_already_finished(): void
    {
        Http::fake();
        $row = $this->row($this->nino, PublicationStatus::Published);
        $job = new PortalAction($row->id, PortalAction::PULL, $this->nino->id);

        app()->call([$job, 'handle']);

        Http::assertNothingSent();
        Notification::assertNothingSent();
    }

    public function test_rerun_after_worker_death_does_not_publish_twice(): void
    {
        $this->fakeMyHome();
        $row = $this->row($this->nino, PublicationStatus::Draft);
        $this->service()->publish($row, $this->nino);
        $job = $this->queue->pushed(PortalAction::class)->last();
        // Воркер взял задание и умер до запроса create: отметка «начато» осталась, action — тоже.
        Cache::add($job->startedKey(), true, 600);

        app()->call([$job, 'handle']);

        Http::assertNothingSent();
        $row->refresh();
        // create не уходил (нет отметки createSentKey): на портале ничего не опубликовано, черновик остаётся.
        $this->assertSame(PublicationStatus::Draft, $row->status);
        $this->assertSame(self::DRAFT_ID, $row->draft_id);
        $this->assertNull($row->action);
    }

    public function test_rerun_after_death_with_create_sent_is_unknown(): void
    {
        $this->fakeMyHome();
        $row = $this->row($this->nino, PublicationStatus::Draft);
        $this->service()->publish($row, $this->nino);
        $job = $this->queue->pushed(PortalAction::class)->last();
        // Воркер умер после того, как statements/create ушёл: исход неизвестен.
        Cache::add($job->startedKey(), true, 600);
        Cache::put($job->createSentKey(), true, 600);

        app()->call([$job, 'handle']);

        Http::assertNothingSent();
        $row->refresh();
        $this->assertSame(PublicationStatus::Unknown, $row->status);
        $this->assertNull($row->external_id); // у MyHome id черновика — не uuid объявления
        $this->assertNull($row->action);
    }

    public function test_publish_interrupted_before_create_keeps_the_draft_not_unknown(): void
    {
        $row = $this->row($this->nino, PublicationStatus::Draft);
        $this->service()->publish($row, $this->nino);
        $job = $this->queue->pushed(PortalAction::class)->last();
        // Таймаут на загрузке фото: задание начиналось, а create не уходил.
        Cache::add($job->startedKey(), true, 600);

        $job->failed(new RuntimeException('timeout'));

        $row->refresh();
        $this->assertSame(PublicationStatus::Draft, $row->status);
        $this->assertSame(self::DRAFT_ID, $row->draft_id);
        $this->assertSame(__('gshome.portals.action.interrupted'), $row->error);
        $this->assertNull($row->action);
    }

    public function test_publish_interrupted_before_the_first_draft_ends_failed(): void
    {
        $row = $this->row($this->nino, PublicationStatus::Queued);
        $this->service()->publish($row, $this->nino);
        $job = $this->queue->pushed(PortalAction::class)->last();
        Cache::add($job->startedKey(), true, 600);

        $job->failed(new RuntimeException('timeout'));

        $this->assertSame(PublicationStatus::Failed, $row->fresh()->status);
    }

    public function test_publish_interrupted_while_reading_back_stays_published(): void
    {
        $row = $this->row($this->nino, PublicationStatus::Draft);
        $this->service()->publish($row, $this->nino);
        $job = $this->queue->pushed(PortalAction::class)->last();
        // Умерли на чтении после публикации: строка уже published, отметка create стоит.
        $row->forceFill(['status' => PublicationStatus::Published, 'external_id' => self::UUID, 'draft_id' => null])->save();
        Cache::add($job->startedKey(), true, 600);
        Cache::put($job->createSentKey(), true, 600);

        $job->failed(new RuntimeException('timeout'));

        $row->refresh();
        $this->assertSame(PublicationStatus::Published, $row->status);
        $this->assertSame(self::UUID, $row->external_id);
    }

    public function test_create_sent_marker_is_set_right_before_myhome_create_only(): void
    {
        $seen = [];
        $key = ''; // ключ отметки известен после постановки задания
        $spy = function (string $name, mixed $answer) use (&$seen, &$key) {
            return function () use ($name, $answer, &$seen, &$key) {
                $seen[$name][] = Cache::has($key);

                return $answer;
            };
        };
        $this->fakeMyHome([
            'static-api-statements.tnet.ge/v1/files/upload-image' => $spy('upload', Http::response($this->fixture('upload'))),
            'api-statements.tnet.ge/v1/statements/drafts/create' => $spy('draft', Http::response($this->fixture('draft-create'))),
            'api-statements.tnet.ge/v1/statements/create' => $spy('create', Http::response($this->fixture('create'))),
        ]);
        $row = $this->row($this->nino, PublicationStatus::Queued);
        $this->service()->publish($row, $this->nino);
        $job = $this->queue->pushed(PortalAction::class)->last();
        $key = $job->createSentKey();

        app()->call([$job, 'handle']);

        $this->assertArrayNotHasKey('draft', $seen); // MyHome без черновика — сразу create (решение 21.12)
        $this->assertCount(1, $seen['upload']); // фото грузятся один раз
        $this->assertSame([false], array_values(array_unique($seen['upload']))); // все — до отметки
        $this->assertSame([true], $seen['create']);
        $this->assertSame(PublicationStatus::Published, $row->fresh()->status);
    }

    public function test_ssge_publish_interrupted_after_create_sent_keeps_the_application_id(): void
    {
        $row = $this->row($this->nino, PublicationStatus::Draft, [
            'portal' => Portal::SsGe, 'portal_account_id' => $this->account($this->nino, Portal::SsGe)->id, 'draft_id' => '37500001',
        ]);
        $this->service()->publish($row, $this->nino);
        $job = $this->queue->pushed(PortalAction::class)->last();
        Cache::add($job->startedKey(), true, 600);
        Cache::put($job->createSentKey(), true, 600);

        $job->failed(new RuntimeException('timeout'));

        $row->refresh();
        $this->assertSame(PublicationStatus::Unknown, $row->status);
        $this->assertSame('37500001', $row->external_id); // «Подтянуть данные» доступно
    }

    public function test_failed_clears_action_and_never_leaves_queued(): void
    {
        $row = $this->service()->saveDraft($this->pin, $this->nino, Portal::MyHome, $this->draft());
        $job = $this->queue->pushed(PortalAction::class)->last();

        $job->failed(new RuntimeException('worker killed'));

        $row->refresh();
        $this->assertNull($row->action);
        $this->assertSame(PublicationStatus::Failed, $row->status);
        // Задание не начиналось (например, не дождалось замка): текст тот же, что в строке, не «прервалось».
        $this->assertNotSame(__('gshome.portals.action.interrupted'), $row->error);
        Notification::assertSentTo($this->nino, PortalActionDone::class, fn (PortalActionDone $n): bool => $n->error === $row->error);
    }

    public function test_notification_renders_in_the_users_locale(): void
    {
        $row = $this->row($this->nino, PublicationStatus::Draft);
        $message = (new PortalActionDone($row->id, PortalAction::PUBLISH, null))->toDatabase($this->nino);

        $this->assertSame(__('gshome.portals.action.done.publish', ['portal' => 'MyHome'], $this->nino->locale->value), $message['title']);
    }

    public function test_failure_notification_carries_the_reason_in_the_recipients_language(): void
    {
        $this->nino->update(['locale' => 'en']);
        $code = ['key' => 'gshome.portals.errors.type_unsupported', 'params' => ['portal' => 'MyHome']];
        $row = $this->row($this->nino, PublicationStatus::Draft, ['error' => 'MyHome: тип объекта не поддерживается порталом.', 'error_code' => $code]);

        $message = (new PortalActionDone($row->id, PortalAction::PUBLISH, $row->error, $code))->toDatabase($this->nino->fresh());

        $this->assertSame('Could not publish on MyHome', $message['title']);
        $this->assertSame(__('gshome.portals.errors.type_unsupported', ['portal' => 'MyHome'], 'en'), $message['body']);

        // Свободный текст портала (без кода) — как есть.
        $free = (new PortalActionDone($row->id, PortalAction::PUBLISH, 'MyHome отклонил данные — x'))->toDatabase($this->nino->fresh());
        $this->assertSame('MyHome отклонил данные — x', $free['body']);
    }

    public function test_job_failure_sends_the_row_code_to_the_bell(): void
    {
        Http::fake();
        $row = $this->service()->saveDraft($this->pin, $this->nino, Portal::MyHome, $this->draft(['propertyType' => 'no_such_type']));
        $this->runLastJob();

        $row->refresh();
        $this->assertSame('gshome.portals.errors.type_unsupported', $row->error_code['key'] ?? null);
        $this->assertSame('MyHome: тип объекта не поддерживается порталом.', $row->error);
        Notification::assertSentTo($this->nino, PortalActionDone::class, fn (PortalActionDone $n): bool => $n->error === $row->error
            && ($n->errorCode['key'] ?? null) === 'gshome.portals.errors.type_unsupported');
    }

    public function test_slot_busy_is_stored_with_its_code(): void
    {
        $row = $this->row($this->nino, PublicationStatus::Draft);
        $this->service()->actionFailed($row, PortalAction::SAVE_DRAFT, new PortalSlotBusy(7), $this->nino);

        $this->assertSame(__('gshome.portals.action.ssge_slot_busy', [], 'ru'), $row->refresh()->error);
        $this->assertSame(__('gshome.portals.action.ssge_slot_busy', [], 'en'), PortalError::ofRow($row, 'en'));
    }

    public function test_bell_for_ssge_free_limit_says_no_money_and_links_to_the_cabinet(): void
    {
        $code = ['key' => 'gshome.portals.errors.ssge_limit_reason', 'params' => ['reason' => 'Balance not enough']];
        $row = $this->row($this->nino, PublicationStatus::Draft, ['portal' => Portal::SsGe, 'portal_account_id' => $this->account($this->nino, Portal::SsGe)->id, 'error' => 'лимит', 'error_code' => $code]);

        $message = (new PortalActionDone($row->id, PortalAction::PUBLISH, 'лимит', $code))->toDatabase($this->nino);

        $this->assertSame(__('gshome.portals.card.money.title', ['portal' => 'ss.ge']), $message['title']);
        $this->assertSame(__('gshome.portals.card.money.limit', ['portal' => 'ss.ge']), $message['body']);
        $this->assertSame(Portal::SsGe->cabinetUrl(), collect($message['actions'])->firstWhere('name', 'cabinet')['url'] ?? null);
    }

    public function test_bell_for_myhome_unpaid_publication_says_no_money(): void
    {
        $row = $this->row($this->nino, PublicationStatus::Published, ['portal_state' => $this->portalState([], 'unpaid')]);

        $message = (new PortalActionDone($row->id, PortalAction::PUBLISH, null))->toDatabase($this->nino);

        $this->assertSame(__('gshome.portals.card.money.title', ['portal' => 'MyHome']), $message['title']);
        $this->assertStringContainsString('«Оплатить»', (string) $message['body']);
        $this->assertSame(Portal::MyHome->cabinetUrl(), collect($message['actions'])->firstWhere('name', 'cabinet')['url'] ?? null);
    }

    // --- Fix round 1 ---

    public function test_pull_promotes_unknown_live_listing_to_published(): void
    {
        $this->fakeMyHome();
        $row = $this->row($this->nino, PublicationStatus::Unknown, ['external_id' => self::UUID, 'error' => 'Outcome unknown']);

        $this->service()->pull($row, $this->lead);
        $this->runLastJob();

        $row->refresh();
        $this->assertSame(PublicationStatus::Published, $row->status);
        $this->assertNotNull($row->published_at);
        $this->assertNotNull($row->expires_at); // MyHome: 30 дней
        $this->assertNotNull($row->external_number);
        $this->assertNull($row->error);
        $this->assertSame(1, Activity::query()->where('event', Journal::PORTAL_PUBLISHED)->where('causer_id', $this->lead->id)->count());
    }

    public function test_unpaid_myhome_listing_gets_no_expiry(): void
    {
        $list = $this->fixture('cabinet-list');
        $list['data']['data'][1]['website_status_id_by_website']['2']['status_id'] = 3; // не оплачено
        $this->fakeMyHome([
            'api-statements.tnet.ge/v1/users/statements*' => Http::response($list),
            // Оплата после публикации не прошла (денег нет) — объявление остаётся «не оплаченным».
            'api-statements.tnet.ge/v2/payments/init-statement-services' => Http::response(['result' => true, 'data' => ['payment_uuid' => 'pay-1']]),
            'api-statements.tnet.ge/v2/payments/checkout*' => Http::response(['result' => true, 'data' => ['total_price' => 0.1]]),
            'api-statements.tnet.ge/v2/payments/pay' => Http::response(['result' => false], 422),
        ]);
        $row = $this->row($this->nino, PublicationStatus::Draft);

        // Публикация: markPublished ставит срок до чтения статуса, чтение после публикации видит «не оплачено».
        $this->service()->publish($row, $this->nino);
        $this->runLastJob();
        $row->refresh();
        $this->assertSame(PublicationStatus::Published, $row->status);
        $this->assertSame('unpaid', $row->portal_state['status']);
        $this->assertNull($row->expires_at);

        // Исход был неизвестен, «Подтянуть» нашло неоплаченное — тоже без срока.
        $row->forceFill(['status' => PublicationStatus::Unknown, 'published_at' => null])->save();
        $this->service()->pull($row, $this->nino);
        $this->runLastJob();
        $row->refresh();
        $this->assertSame(PublicationStatus::Published, $row->status);
        $this->assertNull($row->expires_at);
    }

    public function test_pull_of_unknown_removed_on_portal_frees_the_slot(): void
    {
        $this->fakeMyHome(['api-statements.tnet.ge/v1/statements/edit/*' => Http::response($this->editWith(['deleted_at' => '2026-11-29 10:00:00'])),
            // в списке кабинета записи нет — статус по edit
            'api-statements.tnet.ge/v1/users/statements*' => Http::response(['result' => true, 'data' => ['data' => []]])]);
        $row = $this->row($this->nino, PublicationStatus::Unknown, ['external_id' => self::UUID]);

        $this->service()->pull($row, $this->nino);
        $this->runLastJob();

        $this->assertSame(PublicationStatus::Removed, $row->fresh()->status);
    }

    public function test_new_holder_after_transfer_cannot_act_with_previous_agents_account(): void
    {
        $mariam = User::factory()->agent($this->lead)->create(['name' => 'Agent Mariam']);
        $row = $this->row($this->nino, PublicationStatus::Published, ['portal_state' => $this->portalState()]);
        $this->pin->forceFill(['user_id' => $mariam->id])->save(); // пин передан Мариам, публикация — с учётки Нино

        foreach ([
            fn () => $this->service()->pull($row->fresh(), $mariam),
            fn () => $this->service()->pushOurs($row->fresh(), $mariam),
            fn () => $this->service()->acceptPortal($row->fresh(), $mariam, ['rooms']),
            fn () => $this->service()->editOurs($row->fresh(), $mariam, $this->draft()),
            fn () => $this->service()->saveDraft($this->pin->fresh(), $mariam, Portal::MyHome, $this->draft(['contactName' => 'Agent Mariam', 'contactPhone' => ''])),
        ] as $n => $call) {
            try {
                $call();
                $this->fail("PortalRejected expected for call {$n}");
            } catch (PortalRejected $e) {
                $this->assertStringContainsString('Agent Nino', $e->getMessage());
            }
        }
        Queue::assertNothingPushed();

        // Тимлид Нино — вправе (решение владельца: тимлид действует за своего агента).
        $this->service()->pull($row->fresh(), $this->lead);
        Queue::assertPushed(PortalAction::class, 1);
    }

    public function test_owner_of_the_account_may_act(): void
    {
        $row = $this->row($this->nino, PublicationStatus::Published);

        $this->service()->pull($row, $this->nino);

        Queue::assertPushed(PortalAction::class, 1);
    }

    public function test_non_publish_failures_are_journaled_per_action(): void
    {
        $this->fakeMyHome(['api-statements.tnet.ge/v1/statements/edit/*' => Http::response('down', 503)]);
        $row = $this->row($this->nino, PublicationStatus::Published);

        $this->service()->pull($row, $this->nino);
        $this->runLastJob();

        $this->assertSame(0, Activity::query()->where('event', Journal::PORTAL_PUBLISH_FAILED)->count());
        $failed = Activity::query()->where('event', Journal::PORTAL_ACTION_FAILED)->sole();
        $this->assertSame(PortalAction::PULL, $failed->getExtraProperty('action'));
    }

    public function test_failed_dispatch_restores_a_reused_row(): void
    {
        $removed = $this->row($this->nino, PublicationStatus::Removed, ['external_id' => 'old-uuid', 'external_number' => '26600001']);
        $this->failDispatch();

        try {
            $this->service()->saveDraft($this->pin, $this->nino, Portal::MyHome, $this->draft(['description' => 'new text']));
            $this->fail('dispatch failure expected');
        } catch (RuntimeException) {
        }

        $removed->refresh();
        $this->assertSame(PublicationStatus::Removed, $removed->status);
        $this->assertSame('old-uuid', $removed->external_id);
        $this->assertSame('26600001', $removed->external_number);
        $this->assertSame('Nice flat', $removed->payload['description']);
        $this->assertNull($removed->action);
    }

    public function test_failed_dispatch_leaves_no_new_queued_row(): void
    {
        $this->failDispatch();

        try {
            $this->service()->saveDraft($this->pin, $this->nino, Portal::MyHome, $this->draft());
            $this->fail('dispatch failure expected');
        } catch (RuntimeException) {
        }

        $this->assertSame(0, PortalPublication::query()->withTrashed()->count());
    }

    public function test_failed_dispatch_on_publish_keeps_failed_status(): void
    {
        $row = $this->row($this->nino, PublicationStatus::Failed, ['error' => 'boom']);
        $this->failDispatch();

        try {
            $this->service()->publish($row, $this->nino);
            $this->fail('dispatch failure expected');
        } catch (RuntimeException) {
        }

        $row->refresh();
        $this->assertSame(PublicationStatus::Failed, $row->status);
        $this->assertSame('boom', $row->error);
        $this->assertNull($row->action);
    }

    public function test_accept_is_refused_for_removed_row(): void
    {
        $row = $this->row($this->nino, PublicationStatus::Removed, ['portal_state' => $this->portalState(['rooms' => 4])]);

        $this->expectException(PortalRejected::class);
        $this->service()->acceptPortal($row, $this->nino, ['rooms']);
    }

    private function failDispatch(): void
    {
        $this->mock(Dispatcher::class, function ($mock): void {
            $mock->shouldReceive('dispatch')->andThrow(new RuntimeException('redis down'));
        });
    }

    // --- Fix round 2 ---

    /** ss.ge без входа: токен уже в кеше; get-edit-application отдаёт $edit. */
    private function fakeSsGeEdit(array $edit): void
    {
        Cache::put($this->account($this->nino, Portal::SsGe)->tokenCacheKey(), 'FAKE.SSGE.TOKEN', 3600);
        Http::fake(['api-gateway.ss.ge/v1/RealEstate/get-edit-application*' => Http::response($edit)]);
    }

    private function ssgeUnknownRow(): PortalPublication
    {
        return $this->row($this->nino, PublicationStatus::Unknown, [
            'portal' => Portal::SsGe,
            'portal_account_id' => $this->account($this->nino, Portal::SsGe)->id,
            'external_id' => '37500001',
            'draft_id' => '37500001',
        ]);
    }

    /** @return array<string, mixed> */
    private function ssgeEdit(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Fixtures/portals/ssge/get-edit.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_ssge_unknown_whose_application_is_still_a_draft_goes_back_to_draft(): void
    {
        $edit = $this->ssgeEdit();
        $edit['applicationStatus'] = 6; // create-application не прошёл: заявка — всё ещё черновик (код 6 снят вживую)
        $this->fakeSsGeEdit($edit);
        $row = $this->ssgeUnknownRow();

        $this->service()->pull($row, $this->nino);
        $this->runLastJob();

        $row->refresh();
        $this->assertSame(PublicationStatus::Draft, $row->status);
        $this->assertSame('37500001', $row->draft_id); // id черновика = id заявки: «Опубликовать» и «Удалить черновик» снова работают
        $this->assertNull($row->external_id);
        $this->assertNull($row->external_number);
        $this->assertNull($row->error);
        $this->assertSame('draft', $row->portal_state['status']);
        $this->assertNull($row->published_at);
        $this->assertSame(0, Activity::query()->where('event', Journal::PORTAL_PUBLISHED)->count());
    }

    public function test_dismiss_unknown_frees_the_slot_and_is_journaled(): void
    {
        Http::fake();
        $row = $this->row($this->nino, PublicationStatus::Unknown, ['error' => 'Outcome unknown']);

        $this->service()->dismissUnknown($row, $this->lead);

        $row->refresh();
        $this->assertSame(PublicationStatus::Removed, $row->status);
        $this->assertNull($row->error);
        $this->assertNull($row->action);
        Http::assertNothingSent();
        Queue::assertNothingPushed();
        $event = Activity::query()->where('event', Journal::PORTAL_REMOVED)->sole();
        $this->assertTrue($event->getExtraProperty('manual'));
        $this->assertSame($this->lead->id, $event->causer_id);
        // место свободно: новый черновик на тот же портал
        $this->service()->saveDraft($this->pin, $this->nino, Portal::MyHome, $this->draft());
        Queue::assertPushed(PortalAction::class, 1);
    }

    public function test_dismiss_is_only_for_unknown_and_only_for_who_may_use_the_account(): void
    {
        $published = $this->row($this->nino, PublicationStatus::Published);
        try {
            $this->service()->dismissUnknown($published, $this->nino);
            $this->fail('PortalRejected expected');
        } catch (PortalRejected) {
        }
        $published->forceDelete();

        $row = $this->row($this->nino, PublicationStatus::Unknown);
        try {
            $this->service()->dismissUnknown($row, $this->outsider);
            $this->fail('CrmForbidden expected');
        } catch (CrmForbidden) {
        }
        $mariam = User::factory()->agent($this->lead)->create(['name' => 'Agent Mariam']);
        $this->pin->forceFill(['user_id' => $mariam->id])->save();
        try {
            $this->service()->dismissUnknown($row->fresh(), $mariam);
            $this->fail('PortalRejected expected');
        } catch (PortalRejected $e) {
            $this->assertStringContainsString('Agent Nino', $e->getMessage());
        }
        $this->assertSame(PublicationStatus::Unknown, $row->fresh()->status);
    }

    public function test_dismiss_is_refused_while_an_action_runs(): void
    {
        $row = $this->row($this->nino, PublicationStatus::Unknown, ['action' => PortalAction::PULL]);

        $this->expectException(PortalRejected::class);
        $this->service()->dismissUnknown($row, $this->nino);
    }

    public function test_ssge_unknown_with_live_status_is_promoted(): void
    {
        $edit = $this->ssgeEdit();
        $edit['applicationStatus'] = 0;
        $this->fakeSsGeEdit($edit);
        $row = $this->ssgeUnknownRow();

        $this->service()->pull($row, $this->nino);
        $this->runLastJob();

        $row->refresh();
        $this->assertSame(PublicationStatus::Published, $row->status);
        $this->assertNull($row->draft_id);
        $this->assertNull($row->expires_at); // срок только у MyHome
    }

    public function test_accept_rechecks_status_under_the_lock(): void
    {
        $row = $this->row($this->nino, PublicationStatus::Published, ['portal_state' => $this->portalState(['rooms' => 4])]);
        $stale = PortalPublication::query()->findOrFail($row->id);
        $row->forceFill(['status' => PublicationStatus::Removed])->save(); // пока форма была открыта, строку сняли

        try {
            $this->service()->acceptPortal($stale, $this->nino, ['rooms']);
            $this->fail('PortalRejected expected');
        } catch (PortalRejected) {
        }
        $this->assertSame(3, ListingDraft::fromArray($row->fresh()->payload)->rooms);
    }

    public function test_job_rechecks_account_use_for_the_presser(): void
    {
        // Между захватом и запуском пин передали: нажавший больше не вправе пользоваться учёткой Нино.
        Http::fake();
        $mariam = User::factory()->agent($this->lead)->create(['name' => 'Agent Mariam']);
        $row = $this->row($this->nino, PublicationStatus::Published, ['action' => PortalAction::PULL]);
        $job = new PortalAction($row->id, PortalAction::PULL, $mariam->id);

        app()->call([$job, 'handle']);

        Http::assertNothingSent();
        $row->refresh();
        $this->assertNull($row->action);
        $this->assertSame(PublicationStatus::Published, $row->status);
        $this->assertStringContainsString('Agent Nino', (string) $row->error);
        Notification::assertSentTo($mariam, PortalActionDone::class, fn (PortalActionDone $n): bool => $n->error === $row->error);
    }

    public function test_ssge_save_draft_is_refused(): void
    {
        try {
            $this->service()->saveDraft($this->pin, $this->nino, Portal::SsGe, $this->draft());
            $this->fail('PortalRejected expected');
        } catch (PortalRejected $e) {
            $this->assertSame(__('gshome.portals.action.ssge_no_drafts'), $e->userMessage());
        }
        $this->queue->assertNotPushed(PortalAction::class);
    }

    public function test_myhome_save_draft_still_works(): void
    {
        $this->service()->saveDraft($this->pin, $this->nino, Portal::MyHome, $this->draft());

        $this->queue->assertPushed(PortalAction::class, fn (PortalAction $job) => $job->action === PortalAction::SAVE_DRAFT);
    }

    public function test_publish_request_keys_carry_publication_and_run(): void
    {
        $prefixes = [];
        app()->bind(SsGeGateway::class, function ($app, array $p) use (&$prefixes) {
            $prefixes[] = $p['keyPrefix'];

            return new HttpSsGeGateway($p['account']);
        });
        $this->fakeSsGeEdit($this->ssgeEdit());
        $row = $this->ssgeUnknownRow();

        $this->service()->pull($row, $this->nino);
        $job = $this->runLastJob();

        $this->assertSame(['pub-'.$row->id.'-'.$job->runId], $prefixes);
    }

    /** Обрыв посреди фото ss.ge: id черновика — у строки сразу; следующая публикация перезаписывает свой же черновик. */
    public function test_ssge_publish_keeps_draft_id_after_broken_upload_and_retry_rebuilds_it(): void
    {
        $fx = fn (string $name): array => json_decode((string) file_get_contents(base_path("tests/Fixtures/portals/ssge/{$name}.json")), true);
        $api = 'api-gateway.ss.ge/v1/';
        Http::fake([
            $api.'Account/*' => Http::response([]),
            $api.'RealEstate/get-draft' => Http::sequence()->push($fx('get-draft-empty'), 500)->whenEmpty(Http::response($fx('get-draft-ours'))),
            $api.'RealEstate/create-draft' => Http::response($fx('create-draft')),
            $api.'RealEstate/upload-image' => Http::sequence()->push('boom', 500)->whenEmpty(Http::response($fx('upload-image'))),
            $api.'RealEstate/delete-draft' => Http::response('boom', 500),
            $api.'PaidService/create-application' => Http::response($fx('create-application')),
            $api.'RealEstate/get-edit-application*' => Http::response($fx('get-edit')),
        ]);
        $row = $this->row($this->nino, PublicationStatus::Queued, ['portal' => Portal::SsGe, 'portal_account_id' => PortalAccount::query()->where('user_id', $this->nino->id)->where('portal', 'ssge')->value('id')]);

        $this->service()->publish($row, $this->nino);
        $this->runLastJob();
        $this->assertSame('37500001', $row->fresh()->draft_id);
        $this->assertNotSame(PublicationStatus::Draft, $row->fresh()->status);

        $this->service()->publish($row->fresh(), $this->nino);
        $this->runLastJob();

        $creates = Http::recorded(fn ($r) => str_contains($r->url(), 'create-draft'))->values();
        $this->assertSame(37500001, $creates[1][0]->data()['realEstateApplicationId']); // свой черновик, не новый
        $this->assertSame(PublicationStatus::Published, $row->fresh()->status);
    }

    /** Сбой посреди фото оставил строку Failed с нашим черновиком: «Опубликовать» заново не теряет его id. */
    public function test_ssge_republish_of_failed_row_keeps_our_draft_id(): void
    {
        $account = PortalAccount::query()->where('user_id', $this->nino->id)->where('portal', 'ssge')->firstOrFail();
        $row = $this->row($this->nino, PublicationStatus::Failed, ['portal' => Portal::SsGe, 'portal_account_id' => $account->id, 'draft_id' => '37500001']);

        $again = $this->service()->saveAndPublish($this->pin, $this->nino, Portal::SsGe, $this->draft());

        $this->assertSame($row->id, $again->id);
        $this->assertSame('37500001', $again->fresh()->draft_id);
    }

    public function test_failed_row_of_another_account_does_not_carry_its_draft(): void
    {
        $other = PortalAccount::factory()->portal(Portal::SsGe)->create(['user_id' => $this->nino->id, 'deleted_at' => now()]); // прежний кабинет
        $this->row($this->nino, PublicationStatus::Failed, ['portal' => Portal::SsGe, 'portal_account_id' => $other->id, 'draft_id' => '37500001']);

        $again = $this->service()->saveAndPublish($this->pin, $this->nino, Portal::SsGe, $this->draft());

        $this->assertNull($again->fresh()->draft_id);
    }

    /**
     * Кабинет MyHome: наше объявление «не оплачено» (статус 3), пока не ушёл запрос pay; после — «текущее» (2).
     *
     * @param  array<string, mixed>  $payResponse
     * @return array<string, mixed>
     */
    private function fakeUnpaidMyHome(array $payResponse = ['result' => true, 'data' => ['status' => 'success']], int $payStatus = 200): array
    {
        $state = (object) ['paid' => false];
        $this->fakeMyHome([
            'api-statements.tnet.ge/v1/users/statements*' => function () use ($state) {
                $list = $this->fixture('cabinet-list');
                $list['data']['data'][1]['website_status_id_by_website']['2']['status_id'] = $state->paid ? 2 : 3;

                return Http::response($list);
            },
            'api-statements.tnet.ge/v2/payments/init-statement-services' => Http::response(['result' => true, 'data' => ['payment_uuid' => 'pay-1']]),
            'api-statements.tnet.ge/v2/payments/checkout*' => Http::response(['result' => true, 'data' => ['total_price' => 0.1]]),
            'api-statements.tnet.ge/v2/payments/pay' => function () use ($state, $payResponse, $payStatus) {
                $state->paid = $payStatus === 200 && ($payResponse['data']['status'] ?? null) === 'success';

                return Http::response($payResponse, $payStatus);
            },
        ]);

        return ['state' => $state];
    }

    /** Решение 21.12: MyHome держит новое объявление «не оплаченным» — GS Home сразу платит с баланса. */
    public function test_myhome_publish_pays_an_unpaid_listing_from_the_balance(): void
    {
        $this->fakeUnpaidMyHome();
        $row = $this->row($this->nino, PublicationStatus::Failed);

        $this->service()->publish($row, $this->nino);
        $this->runLastJob();

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'v2/payments/init-statement-services')
            && $r['statement_uuids'] === [self::UUID] && $r['service_types'] === [['id' => 22, 'day' => 30]]);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'v2/payments/pay') && $r['payment_uuid'] === 'pay-1' && $r['pay_method'] === 'balance');
        $row->refresh();
        $this->assertSame(PublicationStatus::Published, $row->status);
        $this->assertSame('active', $row->portal_state['status']);
        $this->assertNull(PortalError::noMoney($row));
    }

    /** В бесплатном лимите объявление сразу активно: оплата не вызывается, деньги не списываются. */
    public function test_myhome_publish_within_the_free_limit_does_not_pay(): void
    {
        $this->fakeMyHome();
        $row = $this->row($this->nino, PublicationStatus::Failed);

        $this->service()->publish($row, $this->nino);
        $this->runLastJob();

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'v2/payments'));
        $this->assertSame('active', $row->fresh()->portal_state['status']);
    }

    /** Денег не хватило: публикация остаётся (объявление создано), «не оплачено», агенту — окно про баланс и кнопка «Оплатить». */
    public function test_myhome_publish_without_money_stays_unpaid_and_tells_the_agent(): void
    {
        $this->fakeUnpaidMyHome(['result' => false, 'message' => 'Not enough balance'], 422);
        $row = $this->row($this->nino, PublicationStatus::Failed);

        $this->service()->publish($row, $this->nino);
        $this->runLastJob();

        $row->refresh();
        $this->assertSame(PublicationStatus::Published, $row->status);
        $this->assertNull($row->error);
        $this->assertSame('unpaid', PortalError::noMoney($row));
        Notification::assertSentTo($this->nino, PortalActionDone::class, fn (PortalActionDone $n): bool => $n->action === PortalAction::PUBLISH && $n->error === null);
    }

    public function test_pay_button_pays_an_unpaid_listing(): void
    {
        $this->fakeUnpaidMyHome();
        $row = $this->row($this->nino, PublicationStatus::Published, ['external_id' => self::UUID, 'portal_state' => ['status' => 'unpaid']]);

        $this->service()->pay($row, $this->nino);
        $this->runLastJob();

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'v2/payments/pay'));
        $this->assertSame('active', $row->fresh()->portal_state['status']);
        $this->assertNull($row->fresh()->error);
        Notification::assertSentTo($this->nino, PortalActionDone::class, fn (PortalActionDone $n): bool => $n->action === PortalAction::PAY && $n->error === null);
    }

    /** Агент уже оплатил в кабинете: свежий статус «активно» — второй раз не платим. */
    public function test_pay_button_does_not_pay_twice(): void
    {
        $this->fakeMyHome();
        $row = $this->row($this->nino, PublicationStatus::Published, ['external_id' => self::UUID, 'portal_state' => ['status' => 'unpaid']]);

        $this->service()->pay($row, $this->nino);
        $this->runLastJob();

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'v2/payments'));
        $this->assertSame('active', $row->fresh()->portal_state['status']);
    }

    public function test_pay_button_without_money_reports_the_balance(): void
    {
        $this->fakeUnpaidMyHome(['result' => true, 'data' => ['status' => 'failed']]);
        $row = $this->row($this->nino, PublicationStatus::Published, ['external_id' => self::UUID, 'portal_state' => ['status' => 'unpaid']]);

        $this->service()->pay($row, $this->nino);
        $this->runLastJob();

        $row->refresh();
        $this->assertSame(PublicationStatus::Published, $row->status);
        $this->assertSame('gshome.portals.errors.myhome_not_paid', $row->error_code['key']);
        $this->assertSame('unpaid', $row->portal_state['status']);
    }

    public function test_pay_is_only_for_myhome(): void
    {
        $row = $this->row($this->nino, PublicationStatus::Published, [
            'portal' => Portal::SsGe, 'portal_account_id' => $this->account($this->nino, Portal::SsGe)->id, 'external_id' => '37500001',
        ]);

        $this->expectException(PortalRejected::class);
        $this->service()->pay($row, $this->nino);
    }
}
