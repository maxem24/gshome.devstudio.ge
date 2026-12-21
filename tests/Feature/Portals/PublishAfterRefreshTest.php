<?php

namespace Tests\Feature\Portals;

use App\Crm\Pins;
use App\Enums\Direction;
use App\Enums\PhoneKind;
use App\Jobs\PortalAction;
use App\Jobs\PublishAfterRefresh;
use App\Models\Company;
use App\Models\ListingPin;
use App\Models\Phone;
use App\Models\PortalAccount;
use App\Models\PortalPublication;
use App\Models\User;
use App\Notifications\PortalActionDone;
use App\Portals\Exceptions\PortalRejected;
use App\Portals\ListingDraft;
use App\Portals\MyHome\MyHomeMapper;
use App\Portals\PhotoFetcher;
use App\Portals\Portal;
use App\Portals\PortalAccountStatus;
use App\Portals\PortalError;
use App\Portals\Publications;
use App\Portals\PublicationStatus;
use App\Portals\SsGe\SsGeMapper;
use App\RealEstate\Listing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;
use RuntimeException;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

/** Решение 2026-12-01: «Опубликовать» с неполной карточкой — сбор полной информации, затем публикация. */
class PublishAfterRefreshTest extends TestCase
{
    use RefreshDatabase;

    private const REFRESH_ID = '9f3c2a1e-7b4d-4c55-9a0e-1d2f3a4b5c6d';

    private User $nino;

    private ListingPin $pin;

    private QueueFake $queue;

    protected function setUp(): void
    {
        parent::setUp();
        RealEstateFake::configure();
        $this->app->instance(PhotoFetcher::class, new PhotoFetcher(fn () => ['93.184.216.34']));
        $this->queue = Queue::fake();
        Notification::fake();
        $lead = User::factory()->teamLead(Company::factory()->create(), Direction::Sale)->create(['name' => 'Lead Levan']);
        $this->nino = User::factory()->agent($lead)->create(['name' => 'Agent Nino']);
        Phone::factory()->heldBy($this->nino)->create(['number' => '+995555000111', 'kind' => PhoneKind::Personal]);
        foreach (Portal::cases() as $portal) {
            PortalAccount::factory()->portal($portal)->status(PortalAccountStatus::Ok)->create(['user_id' => $this->nino->id]);
        }
        $this->fakeRealEstate();
        $this->pin = app(Pins::class)->take(Listing::fromApi(RealEstateFake::listing(), 'ru'), $this->nino);
    }

    /**
     * Карточка 13 в Real Estate. По умолчанию — неполная (без состояния), но её можно актуализировать.
     *
     * @param  array<string, mixed>  $card
     * @param  list<mixed>  $refreshGets
     */
    private function fakeRealEstate(array $card = ['refreshable' => true, 'partial' => true], array $refreshGets = []): void
    {
        $this->resetHttp();
        RealEstateFake::fake(
            cards: [13 => RealEstateFake::listing($card + ['building_status_slug' => 'new_building'])],
            refreshPosts: [Http::response(['data' => RealEstateFake::refresh()], 202)],
            refreshGets: $refreshGets ?: [Http::response(['data' => RealEstateFake::refresh(['status' => 'done'])])],
        );
    }

    /** Черновик MyHome без состояния (как после сохранения с неполной карточкой); цену и фото агент правил. */
    private function draftRow(array $o = []): PortalPublication
    {
        $draft = ListingDraft::fromArray([
            'dealType' => 'sale', 'propertyType' => 'apartment', 'city' => 'tbilisi', 'district' => 'Vake',
            'lat' => 41.7, 'lng' => 44.8, 'areaTotal' => 65.0, 'rooms' => 2, 'condition' => null, 'buildingStatus' => 'new_building',
            'priceGel' => 2332.0, 'priceUsd' => 900.0, 'currency' => 'GEL', 'description' => 'Agent text',
            'photoUrls' => ['https://photos.example.test/a.jpg'], 'amenitySlugs' => [],
            'contactName' => 'Agent Nino', 'contactPhone' => '555000111',
        ]);

        return PortalPublication::query()->create($o + [
            'listing_pin_id' => $this->pin->id, 'user_id' => $this->nino->id,
            'portal_account_id' => PortalAccount::query()->where('user_id', $this->nino->id)->where('portal', 'myhome')->value('id'),
            'account_login' => PortalAccount::query()->where('user_id', $this->nino->id)->where('portal', 'myhome')->value('login'),
            'portal' => Portal::MyHome, 'status' => PublicationStatus::Draft, 'draft_id' => 'D1',
            'contact_name' => 'Agent Nino', 'contact_phone' => '555000111', 'payload' => $draft->toArray(),
        ]);
    }

    /** Http::fake копит заглушки, и первая отвечает на всё: новый набор ответов — с чистого клиента. */
    private function resetHttp(): void
    {
        $this->app->instance(Factory::class, new Factory);
        Http::clearResolvedInstances();
    }

    private function job(?int $startedAt = null): PublishAfterRefresh
    {
        $row = PortalPublication::query()->sole();

        return new PublishAfterRefresh($row->id, $this->nino->id, self::REFRESH_ID, 13, $startedAt ?? now()->timestamp);
    }

    private function runJob(PublishAfterRefresh $job): void
    {
        app()->call([$job, 'handle']);
    }

    private function refreshPosts(): int
    {
        return Http::recorded(fn (Request $r): bool => $r->method() === 'POST' && str_contains($r->url(), '/listings/13/refresh'))->count();
    }

    // --- Нажатие ---

    public function test_missing_fields_on_a_refreshable_card_start_the_refresh_and_wait(): void
    {
        $row = $this->draftRow();

        app(Publications::class)->publish($row, $this->nino);

        $row->refresh();
        $this->assertSame(PortalAction::COLLECT, $row->action);
        $this->assertSame(PublicationStatus::Draft, $row->status);
        $this->assertSame(1, $this->refreshPosts());
        Queue::assertPushed(PublishAfterRefresh::class, fn (PublishAfterRefresh $j): bool => $j->refreshId === self::REFRESH_ID && $j->publicationId === $row->id);
        Queue::assertNotPushed(PortalAction::class);
    }

    public function test_second_press_while_collecting_is_refused_without_a_second_refresh_or_listing(): void
    {
        $row = $this->draftRow();
        app(Publications::class)->publish($row, $this->nino);

        try {
            app(Publications::class)->publish($row->fresh(), $this->nino);
            $this->fail('second press must be refused');
        } catch (PortalRejected $e) {
            $this->assertSame(__('gshome.portals.action.busy'), $e->userMessage());
        }

        $this->assertSame(1, $this->refreshPosts());
        Queue::assertPushed(PublishAfterRefresh::class, 1);
        Queue::assertNotPushed(PortalAction::class);
        $this->assertSame(1, PortalPublication::query()->count());
    }

    public function test_missing_fields_on_a_card_that_cannot_be_refreshed_are_refused_at_once(): void
    {
        $this->fakeRealEstate(['refreshable' => false]);
        $row = $this->draftRow();

        try {
            app(Publications::class)->publish($row, $this->nino);
            $this->fail('PortalRejected expected');
        } catch (PortalRejected $e) {
            $this->assertSame(PortalError::text('gshome.portals.errors.missing_fields', ['portal' => 'MyHome', 'fields' => ['condition']]), $e->userMessage());
            $this->assertStringContainsString('состояние (ремонт)', $e->getMessage());
        }

        $this->assertNull($row->refresh()->action);
        $this->assertSame(0, $this->refreshPosts());
        Queue::assertNothingPushed();
    }

    public function test_card_already_full_publishes_at_once_with_rebuilt_copy(): void
    {
        // Агент собрал полную информацию уже после черновика: копия устарела, а карточка — полная.
        $this->fakeRealEstate(['refreshable' => true, 'condition_slug' => 'white_frame']);
        $row = $this->draftRow();

        app(Publications::class)->publish($row, $this->nino);

        $row->refresh();
        $this->assertSame(PortalAction::PUBLISH, $row->action);
        $this->assertSame('white_frame', $row->payload['condition']);
        $this->assertSame(2332, (int) $row->payload['priceGel']); // правка агента сохранена
        $this->assertSame(0, $this->refreshPosts());
        Queue::assertPushed(PortalAction::class, fn (PortalAction $j): bool => $j->action === PortalAction::PUBLISH);
    }

    public function test_refresh_start_failure_releases_the_row(): void
    {
        $this->resetHttp();
        RealEstateFake::fake(
            cards: [13 => RealEstateFake::listing(['refreshable' => true])],
            refreshPosts: [Http::response(['error' => ['code' => 'refresh_busy', 'message' => 'busy']], 503, ['Retry-After' => '30'])],
        );
        $row = $this->draftRow();

        $this->expectException(PortalRejected::class);
        try {
            app(Publications::class)->publish($row, $this->nino);
        } finally {
            $this->assertNull($row->refresh()->action);
            $this->assertSame(PublicationStatus::Draft, $row->status);
            Queue::assertNothingPushed();
        }
    }

    // --- Задание ---

    public function test_finished_refresh_with_fields_rebuilds_the_copy_and_publishes_the_same_row(): void
    {
        $row = $this->draftRow(['action' => PortalAction::COLLECT]);
        $this->fakeRealEstate(['refreshable' => true, 'condition_slug' => 'white_frame', 'lat' => 41.8]);

        $this->runJob($this->job());

        $row->refresh();
        $this->assertSame(PortalAction::PUBLISH, $row->action);
        $this->assertSame('white_frame', $row->payload['condition']);
        // Точка в копии — с первой сборки, агент её не менял (agentEdited пуст): берётся свежая с сайта (ревью #27).
        $this->assertEqualsWithDelta(41.8, $row->payload['lat'], 0.001);
        $this->assertSame('Agent text', $row->payload['description']); // правки агента — поверх
        $this->assertSame(['https://photos.example.test/a.jpg'], $row->payload['photoUrls']);
        $this->assertSame('555000111', $row->payload['contactPhone']); // контакт строки
        $this->assertSame(1, PortalPublication::query()->count());
        $publish = $this->queue->pushed(PortalAction::class)->sole();
        $this->assertSame([$row->id, PortalAction::PUBLISH], [$publish->publicationId, $publish->action]);

        // Задание публикации проходит обычный путь и публикует ту же строку.
        $fixture = fn (string $name): array => json_decode((string) file_get_contents(base_path("tests/Fixtures/portals/myhome/{$name}.json")), true, flags: JSON_THROW_ON_ERROR);
        $this->resetHttp();
        Http::fake([
            'accounts.tnet.ge/api/ka/user/auth' => Http::response($fixture('auth')),
            'photos.example.test/*' => Http::response('JPEGBYTES', 200, ['Content-Type' => 'image/jpeg']),
            'static-api-statements.tnet.ge/v1/files/upload-image' => Http::response($fixture('upload')),
            'api-statements.tnet.ge/v1/statements/create' => Http::response($fixture('create')),
            'api-statements.tnet.ge/v1/statements/drafts/delete/*' => Http::response($fixture('draft-delete')),
            'api-statements.tnet.ge/v1/statements/edit/*' => Http::response($fixture('edit')),
            'api-statements.tnet.ge/v1/users/statements*' => Http::response($fixture('cabinet-list')),
        ]);
        RealEstateFake::fake(); // коды порталов
        app()->call([$publish, 'handle']);

        $row->refresh();
        $this->assertSame(PublicationStatus::Published, $row->status);
        $this->assertNull($row->action);
        $create = Http::recorded(fn (Request $r): bool => str_contains($r->url(), 'statements/create'))->sole()[0];
        $this->assertStringContainsString('condition_id', $create->body());
    }

    public function test_fields_still_missing_after_refresh_fail_with_translated_text_and_keep_the_draft(): void
    {
        $row = $this->draftRow(['action' => PortalAction::COLLECT]);
        $before = $row->fresh()?->payload;
        $this->fakeRealEstate(['refreshable' => true, 'partial' => false]); // и после сбора состояния нет

        $this->runJob($this->job());

        $row->refresh();
        $this->assertNull($row->action);
        $this->assertSame(PublicationStatus::Draft, $row->status);
        $this->assertSame($before, $row->payload);
        $this->assertSame('gshome.portals.errors.missing_after_refresh', $row->error_code['key'] ?? null);
        $this->assertStringContainsString('состояние (ремонт)', (string) $row->error);
        $this->assertSame(
            'MyHome does not publish without: condition (renovation). Fill them in the publish window. The listing was not published.',
            PortalError::ofRow($row, 'en'),
        );
        Queue::assertNotPushed(PortalAction::class);
        Notification::assertSentTo($this->nino, PortalActionDone::class, fn (PortalActionDone $n): bool => $n->action === PortalAction::PUBLISH
            && ($n->errorCode['key'] ?? null) === 'gshome.portals.errors.missing_after_refresh');
    }

    /** 21.12.2026, объявление 581415: собственник удалил его на ss.ge, карточка в Real Estate отвечает 404. */
    public function test_listing_removed_on_the_site_says_so_with_site_and_time(): void
    {
        $row = $this->draftRow(['action' => PortalAction::COLLECT]);
        $this->fakeRemoved('2026-12-21T15:55:00+00:00');

        $this->runJob($this->job());

        $row->refresh();
        $this->assertNull($row->action);
        $this->assertSame([
            'key' => 'gshome.portals.errors.listing_removed',
            'params' => ['site' => 'ss.ge', 'time' => '21.12.2026 19:55'],
        ], $row->error_code);
        $this->assertSame('Объявление снято на ss.ge (проверено 21.12.2026 19:55). Уточните у собственника, актуально ли оно.', $row->error);
        Queue::assertNotPushed(PortalAction::class);
        Notification::assertSentTo($this->nino, PortalActionDone::class);
    }

    public function test_listing_removed_without_check_time_has_its_own_text(): void
    {
        $row = $this->draftRow(['action' => PortalAction::COLLECT]);
        $this->fakeRemoved(null);

        $this->runJob($this->job());

        $this->assertSame('gshome.portals.errors.listing_removed_no_time', $row->refresh()->error_code['key'] ?? null);
    }

    public function test_missing_card_that_is_not_removed_is_still_listing_gone(): void
    {
        $row = $this->draftRow(['action' => PortalAction::COLLECT]);
        $this->resetHttp();
        RealEstateFake::fake(refreshGets: [Http::response(['data' => RealEstateFake::refresh(['status' => 'done'])])]);

        $this->runJob($this->job());

        $this->assertSame('gshome.portals.errors.listing_gone', $row->refresh()->error_code['key'] ?? null);
    }

    private function fakeRemoved(?string $checkedAt): void
    {
        $this->resetHttp();
        RealEstateFake::fake(refreshGets: [Http::response(['data' => RealEstateFake::refresh([
            'status' => 'done',
            'items' => [
                ['id' => 99, 'source' => 'myhome_ge', 'status' => 'active', 'outcome' => 'recent', 'checked_at' => '2026-12-20T10:00:00+00:00'],
                ['id' => 13, 'source' => 'ss_ge', 'status' => 'inactive', 'outcome' => 'recent', 'checked_at' => $checkedAt],
            ],
            'listing' => RealEstateFake::listing(['status' => 'inactive']),
        ])])]);
    }

    /** Участок и «не готовая» коммерция: отказ при нажатии, без сбора и без задания. */
    public function test_land_is_refused_at_once_without_a_refresh(): void
    {
        $row = $this->draftRow();
        $row->forceFill(['payload' => ['propertyType' => 'land'] + $row->payload])->save();

        try {
            app(Publications::class)->publish($row, $this->nino);
            $this->fail('PortalRejected expected');
        } catch (PortalRejected $e) {
            $this->assertSame('gshome.portals.errors.land_in_cabinet', $e->errorCode()['key'] ?? null);
        }

        $this->assertNull($row->refresh()->action);
        $this->assertSame(0, $this->refreshPosts());
        Queue::assertNothingPushed();
    }

    public function test_lost_refresh_releases_the_lock_with_an_error(): void
    {
        $row = $this->draftRow(['action' => PortalAction::COLLECT]);
        $this->fakeRealEstate(refreshGets: [Http::response(['error' => ['code' => 'not_found']], 404)]);

        $this->runJob($this->job());

        $row->refresh();
        $this->assertNull($row->action);
        $this->assertSame('gshome.portals.errors.refresh_lost', $row->error_code['key'] ?? null);
        Queue::assertNothingPushed();
        Notification::assertSentTo($this->nino, PortalActionDone::class);
    }

    public function test_timeout_releases_the_lock_with_an_error(): void
    {
        $row = $this->draftRow(['action' => PortalAction::COLLECT]);
        $this->fakeRealEstate(refreshGets: [Http::response(['data' => RealEstateFake::refresh(['status' => 'running'])])]);

        $this->runJob($this->job(now()->subSeconds(PublishAfterRefresh::CAP_SECONDS + 1)->timestamp));

        $row->refresh();
        $this->assertNull($row->action);
        $this->assertSame(PublicationStatus::Draft, $row->status);
        $this->assertSame('gshome.portals.errors.refresh_timeout', $row->error_code['key'] ?? null);
        Queue::assertNothingPushed();
    }

    public function test_real_estate_refusal_releases_the_lock(): void
    {
        $row = $this->draftRow(['action' => PortalAction::COLLECT, 'status' => PublicationStatus::Queued, 'draft_id' => null]);
        $this->fakeRealEstate(refreshGets: [Http::response(['error' => ['code' => 'forbidden', 'message' => 'no']], 403)]);

        $this->runJob($this->job());

        $row->refresh();
        $this->assertNull($row->action);
        $this->assertSame(PublicationStatus::Failed, $row->status); // на портале ничего не было
        $this->assertSame('gshome.portals.errors.refresh_failed', $row->error_code['key'] ?? null);
    }

    public function test_running_refresh_polls_again_and_keeps_the_lock(): void
    {
        $row = $this->draftRow(['action' => PortalAction::COLLECT]);
        $this->fakeRealEstate(refreshGets: [Http::response(['data' => RealEstateFake::refresh(['status' => 'running'])])]);

        $this->runJob($this->job());

        $this->assertSame(PortalAction::COLLECT, $row->refresh()->action);
        Queue::assertPushed(PublishAfterRefresh::class, 1);
    }

    public function test_crashed_job_releases_the_lock(): void
    {
        $row = $this->draftRow(['action' => PortalAction::COLLECT]);

        $this->job()->failed(new RuntimeException('boom'));

        $this->assertNull($row->refresh()->action);
        $this->assertNotNull($row->error);
    }

    public function test_job_ignores_a_row_that_is_no_longer_collecting(): void
    {
        $row = $this->draftRow(); // замок уже снят

        $this->runJob($this->job());

        $this->assertNull($row->refresh()->action);
        $this->assertNull($row->error);
        Queue::assertNothingPushed();
    }

    public function test_late_failure_of_a_duplicate_job_does_not_release_a_row_already_handed_to_publish(): void
    {
        // Копия B прочитала строку ещё «collect», а копия A тем временем передала её в публикацию.
        $row = $this->draftRow(['action' => PortalAction::COLLECT]);
        $this->fakeRealEstate(refreshGets: [Http::response(['error' => ['code' => 'not_found']], 404)]);
        $handedOff = false;
        PortalPublication::retrieved(function (PortalPublication $loaded) use (&$handedOff): void {
            if (! $handedOff && $loaded->action === PortalAction::COLLECT) {
                $handedOff = true;
                PortalPublication::query()->whereKey($loaded->id)->update(['action' => PortalAction::PUBLISH]);
            }
        });

        $this->runJob($this->job());

        $row->refresh();
        $this->assertSame(PortalAction::PUBLISH, $row->action);
        $this->assertNull($row->error);
        $this->assertSame(PublicationStatus::Draft, $row->status);
        Notification::assertNothingSent();
    }

    public function test_collect_failed_on_a_stale_model_changes_nothing(): void
    {
        $stale = $this->draftRow(['action' => PortalAction::COLLECT]);
        PortalPublication::query()->whereKey($stale->id)->update(['action' => PortalAction::PUBLISH]);

        $released = app(Publications::class)->collectFailed($stale, PortalRejected::because('gshome.portals.errors.refresh_timeout'), $this->nino);

        $this->assertFalse($released);
        $current = PortalPublication::query()->findOrFail($stale->id);
        $this->assertSame(PortalAction::PUBLISH, $current->action);
        $this->assertNull($current->error);
    }

    public function test_stale_collect_can_be_pressed_again(): void
    {
        // Цепочка заданий сбора потерялась: строка не должна висеть «собираем…» навсегда.
        $row = $this->draftRow(['action' => PortalAction::COLLECT]);
        PortalPublication::query()->whereKey($row->id)->update(['updated_at' => now()->subSeconds(PortalPublication::STALE_COLLECT_SECONDS + 1)]);
        $this->assertFalse($row->refresh()->isBusy());

        app(Publications::class)->publish($row, $this->nino);

        $this->assertSame(PortalAction::COLLECT, $row->refresh()->action);
        $this->assertTrue($row->isBusy());
        Queue::assertPushed(PublishAfterRefresh::class, 1);
    }

    public function test_fresh_collect_is_still_busy(): void
    {
        $row = $this->draftRow(['action' => PortalAction::COLLECT]);

        $this->expectException(PortalRejected::class);
        app(Publications::class)->publish($row, $this->nino);
    }

    public function test_rebuild_scrubs_owner_phone_from_agent_description_after_refresh(): void
    {
        // Агент вставил номер, которого до актуализации в карточке не было; после неё это номер собственника.
        $row = $this->draftRow(['action' => PortalAction::COLLECT]);
        $payload = $row->payload;
        $payload['description'] = 'Звоните 322112233'; // городской: без номера собственника его не узнать
        $row->forceFill(['payload' => $payload])->save();
        $this->fakeRealEstate(['refreshable' => true, 'condition_slug' => 'white_frame', 'contact' => ['phone' => '322112233', 'phone_e164' => '+995322112233']]);

        $this->runJob($this->job());

        $row->refresh();
        $this->assertSame(PortalAction::PUBLISH, $row->action);
        $this->assertStringNotContainsString('322112233', (string) $row->payload['description']);
        $this->assertStringContainsString('Звоните', (string) $row->payload['description']);
    }

    // --- ss.ge ---

    public function test_ssge_house_needs_house_and_yard_area(): void
    {
        $mapper = app(SsGeMapper::class);
        $house = ListingDraft::fromArray(['propertyType' => 'house', 'areaTotal' => 120.0, 'yardArea' => null]);

        $this->assertSame(['yard_area'], $mapper->missingForPublish($house));
        $this->assertSame([], $mapper->missingForPublish(ListingDraft::fromArray(['propertyType' => 'house', 'areaTotal' => 120.0, 'yardArea' => 300.0])));
        $this->assertSame([], $mapper->missingForPublish(ListingDraft::fromArray(['propertyType' => 'apartment'])));
        $this->assertSame(['house_area', 'yard_area'], $mapper->missingForPublish(ListingDraft::fromArray(['propertyType' => 'dacha'])));
    }

    /** 12.2026, прод: «The area field is required» — дом без площади уходил на MyHome и возвращался отказом. */
    public function test_myhome_house_without_area_is_not_sent(): void
    {
        $house = ['condition' => 'black_frame', 'buildingStatus' => 'under_construction', 'lat' => 41.7, 'lng' => 44.8, 'rooms' => 5];
        $mapper = new MyHomeMapper;
        $this->assertSame(['house_area'], $mapper->missingForPublish(ListingDraft::fromArray(['propertyType' => 'house'] + $house)));
        $this->assertSame(['house_area'], $mapper->missingForPublish(ListingDraft::fromArray(['propertyType' => 'dacha', 'areaTotal' => 0.0] + $house)));
        $this->assertSame([], $mapper->missingForPublish(ListingDraft::fromArray(['propertyType' => 'house', 'areaTotal' => 180.0] + $house)));
        $this->assertSame([], $mapper->missingForPublish(ListingDraft::fromArray(['propertyType' => 'apartment'] + $house)));
    }
}
