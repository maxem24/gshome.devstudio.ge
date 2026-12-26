<?php

namespace Tests\Feature\Portals;

use App\Crm\Exceptions\CrmForbidden;
use App\Crm\Journal;
use App\Enums\Direction;
use App\Enums\PhoneKind;
use App\Models\Company;
use App\Models\ListingObject;
use App\Models\ListingPin;
use App\Models\Phone;
use App\Models\PortalAccount;
use App\Models\PortalPublication;
use App\Models\User;
use App\Portals\Exceptions\AlreadyPublished;
use App\Portals\Exceptions\PortalOutcomeUnknown;
use App\Portals\Exceptions\PortalRejected;
use App\Portals\ListingDraft;
use App\Portals\Portal;
use App\Portals\PortalAccountStatus;
use App\Portals\Publications;
use App\Portals\PublicationStatus;
use App\Portals\PublishedRef;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class PublicationsTest extends TestCase
{
    use RefreshDatabase;

    private User $lead;

    private User $nino;

    private User $outsider;

    private ListingPin $pin;

    protected function setUp(): void
    {
        parent::setUp();
        $company = Company::factory()->create();
        $this->lead = User::factory()->teamLead($company, Direction::Rent)->create();
        $this->nino = User::factory()->agent($this->lead)->create();
        $this->outsider = User::factory()->teamLead(Company::factory()->create(), Direction::Rent)->create();
        $this->pin = $this->pinFor($this->nino);
        // Черновик строят для того, кто нажал: контакт — его личный номер (DraftBuilder::build).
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

    /** @param  array<string, mixed>  $o */
    private function draft(array $o = []): ListingDraft
    {
        return new ListingDraft(...array_replace([
            'dealType' => 'rent', 'propertyType' => 'apartment',
            'city' => 'tbilisi', 'district' => 'Isani', 'subdistrict' => '12',
            'street' => 'Street', 'streetNumber' => '49', 'lat' => 41.7075, 'lng' => 44.8703,
            'areaTotal' => 75.0, 'rooms' => 3, 'bedrooms' => 2, 'floor' => 5, 'floorsTotal' => 9,
            'condition' => 'newly_renovated', 'buildingStatus' => 'old_building',
            'priceGel' => 900.0, 'priceUsd' => 330.5, 'currency' => 'GEL',
            'description' => 'Nice flat', 'photoUrls' => ['https://photos.example.test/a.jpg'], 'amenitySlugs' => [],
            'contactName' => 'Agent Nino', 'contactPhone' => '555000111',
        ], $o));
    }

    private function leadDraft(): ListingDraft
    {
        return $this->draft(['contactName' => 'Lead Levan', 'contactPhone' => '555000222']);
    }

    /** @return list<PortalPublication> */
    private function startBoth(): array
    {
        return $this->service()->start($this->pin, $this->nino, [Portal::MyHome, Portal::SsGe], $this->draft());
    }

    public function test_start_creates_queued_row_per_portal_and_journals(): void
    {
        $rows = $this->startBoth();

        $this->assertCount(2, $rows);
        $this->assertSame([Portal::MyHome, Portal::SsGe], array_map(fn ($r) => $r->portal, $rows));
        foreach ($rows as $row) {
            $this->assertSame(PublicationStatus::Queued, $row->fresh()->status);
            $this->assertSame($this->pin->id, $row->listing_pin_id);
            $this->assertSame($this->nino->id, $row->user_id);
            $this->assertSame('Agent Nino', $row->contact_name);
            $this->assertSame('555000111', $row->contact_phone);
            $this->assertSame('Nice flat', $row->fresh()->payload['description']);
        }
        $this->assertSame(2, Activity::query()->where('event', Journal::PORTAL_PUBLISH_REQUESTED)->where('causer_id', $this->nino->id)->count());
        $this->assertSame('portal.publish_requested', Journal::PORTAL_PUBLISH_REQUESTED);
    }

    public function test_rows_store_the_account_of_the_user_who_clicked(): void
    {
        // Тимлид действует за агента: строка получает учётку тимлида, а не держателя пина.
        $rows = $this->service()->start($this->pin, $this->lead, [Portal::MyHome, Portal::SsGe], $this->leadDraft());

        foreach ($rows as $row) {
            $account = PortalAccount::query()->where('user_id', $this->lead->id)->where('portal', $row->portal->value)->sole();
            $this->assertSame($account->id, $row->fresh()->portal_account_id);
        }
    }

    public function test_draft_built_for_another_person_is_a_programming_error(): void
    {
        // Тимлид нажал за агента, а черновик собран для агента (его номер): портал отказал бы, строк быть не должно.
        try {
            $this->service()->start($this->pin, $this->lead, [Portal::MyHome, Portal::SsGe], $this->draft());
            $this->fail('InvalidArgumentException expected');
        } catch (InvalidArgumentException) {
            $this->assertSame(0, PortalPublication::query()->count());
        }
    }

    public function test_start_without_account_is_rejected_and_creates_nothing(): void
    {
        PortalAccount::query()->where('user_id', $this->nino->id)->where('portal', 'ssge')->forceDelete();

        try {
            $this->startBoth();
            $this->fail('PortalRejected expected');
        } catch (PortalRejected $e) {
            $this->assertStringContainsString('ss.ge', $e->getMessage());
            $this->assertStringContainsString('Мои порталы', $e->getMessage());
        }
        $this->assertSame(0, PortalPublication::query()->count());
    }

    public function test_cleared_account_is_not_an_account(): void
    {
        PortalAccount::query()->where('user_id', $this->nino->id)->where('portal', 'myhome')->firstOrFail()->delete();

        $this->expectException(PortalRejected::class);
        $this->service()->start($this->pin, $this->nino, [Portal::MyHome], $this->draft());
    }

    public function test_only_auth_failed_and_phone_not_approved_block(): void
    {
        $account = PortalAccount::query()->where('user_id', $this->nino->id)->where('portal', 'ssge')->firstOrFail();

        foreach ([[PortalAccountStatus::AuthFailed, 'войдите заново'], [PortalAccountStatus::PhoneNotApproved, 'подтвердите номер']] as [$status, $text]) {
            $account->forceFill(['status' => $status])->save();
            try {
                $this->service()->start($this->pin, $this->nino, [Portal::MyHome, Portal::SsGe], $this->draft());
                $this->fail('PortalRejected expected');
            } catch (PortalRejected $e) {
                $this->assertStringContainsString($text, $e->getMessage());
            }
            $this->assertSame(0, PortalPublication::query()->count());
        }

        foreach ([PortalAccountStatus::Unchecked, PortalAccountStatus::Checking, PortalAccountStatus::Unavailable, PortalAccountStatus::Ok] as $status) {
            $account->forceFill(['status' => $status])->save();
            $rows = $this->service()->start($this->pin, $this->nino, [Portal::SsGe], $this->draft());
            $this->assertSame($account->id, $rows[0]->portal_account_id);
            $rows[0]->forceFill(['status' => PublicationStatus::Failed])->save();
        }
    }

    public function test_team_lead_can_start_for_agents_pin(): void
    {
        $rows = $this->service()->start($this->pin, $this->lead, [Portal::SsGe], $this->leadDraft());

        $this->assertCount(1, $rows);
        $this->assertSame($this->lead->id, $rows[0]->user_id);
    }

    public function test_start_forbidden_for_outsider(): void
    {
        $this->expectException(CrmForbidden::class);
        try {
            $this->service()->start($this->pin, $this->outsider, [Portal::MyHome], $this->draft());
        } finally {
            $this->assertSame(0, PortalPublication::query()->count());
        }
    }

    public function test_start_forbidden_for_closed_pin(): void
    {
        $closed = $this->pinFor($this->nino, ListingPin::CLOSED);

        $this->expectException(CrmForbidden::class);
        $this->service()->start($closed, $this->nino, [Portal::MyHome], $this->draft());
    }

    public function test_repeat_on_active_statuses_is_refused_and_creates_nothing(): void
    {
        $rows = $this->startBoth();

        foreach ([PublicationStatus::Queued, PublicationStatus::Publishing, PublicationStatus::Published, PublicationStatus::Unknown] as $status) {
            $rows[0]->forceFill(['status' => $status])->save();
            try {
                $this->service()->start($this->pin, $this->nino, [Portal::MyHome], $this->draft());
                $this->fail("AlreadyPublished expected for {$status->value}");
            } catch (AlreadyPublished) {
            }
        }
        $this->assertSame(2, PortalPublication::query()->count());
    }

    public function test_repeat_is_atomic_when_one_portal_is_busy(): void
    {
        $this->service()->start($this->pin, $this->nino, [Portal::SsGe], $this->draft());

        try {
            $this->service()->start($this->pin, $this->nino, [Portal::MyHome, Portal::SsGe], $this->draft());
            $this->fail('AlreadyPublished expected');
        } catch (AlreadyPublished) {
        }
        $this->assertSame(1, PortalPublication::query()->count());
    }

    public function test_repeat_allowed_after_failed_or_removed(): void
    {
        $rows = $this->startBoth();
        $this->service()->markFailed($rows[0], 'boom');
        $this->service()->markRemoved($rows[1]);

        $again = $this->service()->start($this->pin, $this->nino, [Portal::MyHome, Portal::SsGe], $this->draft());

        $this->assertCount(2, $again);
        $this->assertSame(4, PortalPublication::query()->count());
    }

    public function test_database_refuses_duplicate_active_row(): void
    {
        [$row] = $this->startBoth();

        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('portal_publications')->insert([
            'listing_pin_id' => $this->pin->id, 'user_id' => $this->nino->id, 'portal' => $row->portal->value,
            'status' => 'queued', 'contact_name' => 'x', 'contact_phone' => 'y', 'payload' => '{}',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_database_refuses_unknown_status_and_portal(): void
    {
        $base = [
            'listing_pin_id' => $this->pin->id, 'user_id' => $this->nino->id, 'portal' => 'myhome',
            'status' => 'queued', 'contact_name' => 'x', 'contact_phone' => 'y', 'payload' => '{}',
            'created_at' => now(), 'updated_at' => now(),
        ];
        foreach (['status' => 'weird', 'portal' => 'olx'] as $column => $value) {
            try {
                DB::transaction(fn () => DB::table('portal_publications')->insert([$column => $value] + $base));
                $this->fail("check on {$column} expected");
            } catch (QueryException) {
            }
        }
        $this->assertSame(0, PortalPublication::query()->count());
    }

    public function test_payload_is_scrubbed_recursively_case_insensitive(): void
    {
        $service = $this->service();
        $row = $service->start($this->pin, $this->nino, [Portal::MyHome], $this->draft())[0];

        $dirty = [
            'ok' => 'keep', 'Password' => 'p', 'TOKEN' => 't', 'Authorization' => 'Bearer x',
            'nested' => ['access_token' => 'a', 'RefreshToken' => 'r', 'AccessToken' => 'a2', 'deep' => [['refresh_token' => 'r', 'ok' => 1]]],
            'headers' => ['Global-Authorization' => 'g', 'Accept' => 'json'],
        ];
        $service->markPublished($row, new PublishedRef('26671397', 'https://www.myhome.ge/pr/26671397/', $dirty));

        $response = $row->fresh()->response;
        $this->assertSame('keep', $response['ok']);
        $this->assertSame([['ok' => 1]], $response['nested']['deep']);
        $this->assertSame(['Accept' => 'json'], $response['headers']);
        $json = strtolower(json_encode($response, JSON_THROW_ON_ERROR));
        foreach (['password', '"token"', 'authorization', 'access_token', 'refresh_token', 'accesstoken', 'refreshtoken'] as $needle) {
            $this->assertStringNotContainsString($needle, $json);
        }
        $this->assertArrayNotHasKey('password', $row->fresh()->payload);
    }

    public function test_start_scrubs_payload_of_secret_keys(): void
    {
        $draft = $this->draft(['description' => 'password: kept as text value']);
        $row = $this->service()->start($this->pin, $this->nino, [Portal::MyHome], $draft)[0];

        foreach (['password', 'token', 'authorization', 'access_token', 'refresh_token'] as $key) {
            $this->assertArrayNotHasKey($key, $row->fresh()->payload);
        }
        $this->assertSame(Portal::MyHome, $row->fresh()->portal);
    }

    public function test_mark_publishing(): void
    {
        $row = $this->startBoth()[0];

        $this->service()->markPublishing($row);

        $this->assertSame(PublicationStatus::Publishing, $row->fresh()->status);
    }

    public function test_mark_published_myhome_expires_in_30_days(): void
    {
        $this->travelTo(now()->startOfSecond());
        [$myhome, $ssge] = $this->startBoth();

        $this->service()->markPublished($myhome, new PublishedRef('26671397', 'https://www.myhome.ge/pr/26671397/', ['id' => 26671397]));
        $this->service()->markPublished($ssge, new PublishedRef('37478307', 'https://home.ss.ge/ka/real-estate/37478307', []));

        $myhome->refresh();
        $this->assertSame(PublicationStatus::Published, $myhome->status);
        $this->assertSame('26671397', $myhome->external_id);
        $this->assertSame('https://www.myhome.ge/pr/26671397/', $myhome->external_url);
        $this->assertTrue($myhome->published_at->equalTo(now()));
        $this->assertTrue($myhome->expires_at->equalTo(now()->addDays(30)));
        $this->assertSame(['id' => 26671397], $myhome->response);

        $ssge->refresh();
        $this->assertSame('37478307', $ssge->external_id);
        $this->assertNotNull($ssge->published_at);
        $this->assertNull($ssge->expires_at);
        $this->assertSame(2, Activity::query()->where('event', Journal::PORTAL_PUBLISHED)->count());
    }

    public function test_mark_failed_stores_error_and_journals(): void
    {
        $row = $this->startBoth()[0];

        $this->service()->markFailed($row, new PortalRejected('Price is required', ['price' => ['required']]));

        $row->refresh();
        $this->assertSame(PublicationStatus::Failed, $row->status);
        $this->assertStringContainsString('Price is required', (string) $row->error);
        $this->assertNull($row->external_id);
        $this->assertSame(1, Activity::query()->where('event', Journal::PORTAL_PUBLISH_FAILED)->count());
    }

    public function test_mark_failed_with_string(): void
    {
        $row = $this->startBoth()[0];

        $this->service()->markFailed($row, 'timeout');

        $this->assertSame('timeout', $row->fresh()->error);
    }

    public function test_mark_failed_outcome_unknown_keeps_application_id(): void
    {
        $row = $this->startBoth()[1];

        $this->service()->markFailed($row, new PortalOutcomeUnknown('No response', '987654'));

        $row->refresh();
        $this->assertSame(PublicationStatus::Unknown, $row->status);
        $this->assertSame('987654', $row->external_id);
        $this->assertStringContainsString('987654', (string) $row->error);
        $this->assertStringContainsString('check the portal', (string) $row->error);
    }

    public function test_mark_failed_outcome_unknown_without_id(): void
    {
        $row = $this->startBoth()[0];

        $this->service()->markFailed($row, new PortalOutcomeUnknown('MyHome: create не ответил'));

        $row->refresh();
        $this->assertSame(PublicationStatus::Unknown, $row->status);
        $this->assertNull($row->external_id);
        $this->assertStringContainsString('check the portal', (string) $row->error);
        $this->assertSame(1, Activity::query()->where('event', Journal::PORTAL_PUBLISH_FAILED)->count());
    }

    /** Исход неизвестен — объявление могло появиться: вторая публикация дала бы дубль. */
    public function test_unknown_outcome_blocks_start(): void
    {
        [$myhome] = $this->startBoth();
        $this->service()->markFailed($myhome, new PortalOutcomeUnknown('No response'));

        $this->expectException(AlreadyPublished::class);
        $this->service()->start($this->pin, $this->nino, [Portal::MyHome], $this->draft());
    }

    public function test_failed_does_not_block_start(): void
    {
        [$myhome] = $this->startBoth();
        $this->service()->markFailed($myhome, 'boom');

        $this->assertCount(1, $this->service()->start($this->pin, $this->nino, [Portal::MyHome], $this->draft()));
    }

    /** Повтор той же записи после failed: снова publishing. */
    public function test_retry_reuses_the_failed_row(): void
    {
        [$myhome] = $this->startBoth();
        $this->service()->markFailed($myhome, 'boom');

        $this->service()->markPublishing($myhome);

        $myhome->refresh();
        $this->assertSame(PublicationStatus::Publishing, $myhome->status);
        $this->assertNull($myhome->error);
        $this->assertSame(2, PortalPublication::query()->count());
    }

    /** Повтора нет из unknown, published и publishing: объявление уже есть или могло появиться. */
    public function test_retry_is_refused_from_unknown_published_and_publishing(): void
    {
        [$myhome] = $this->startBoth();
        foreach ([PublicationStatus::Unknown, PublicationStatus::Published, PublicationStatus::Publishing] as $status) {
            $myhome->forceFill(['status' => $status])->save();
            try {
                $this->service()->markPublishing($myhome);
                $this->fail("AlreadyPublished expected from {$status->value}");
            } catch (AlreadyPublished) {
            }
            $this->assertSame($status, $myhome->fresh()->status);
        }
    }

    /** Пока запись была failed, человек начал новую публикацию; повтор старой упирается в индекс. */
    public function test_reactivation_race_is_already_published(): void
    {
        [$old] = $this->startBoth();
        $this->service()->markFailed($old, 'boom');
        $this->service()->start($this->pin, $this->nino, [Portal::MyHome], $this->draft());

        try {
            $this->service()->markPublishing($old);
            $this->fail('AlreadyPublished expected');
        } catch (AlreadyPublished) {
        }
        $this->assertSame(PublicationStatus::Failed, $old->status); // модель не осталась в несохранённом статусе
        $this->assertSame(PublicationStatus::Failed, $old->fresh()->status);
        $this->assertSame(3, PortalPublication::query()->count()); // транзакция теста жива: запрос после отказа проходит
    }

    public function test_database_counts_unknown_as_active(): void
    {
        [$row] = $this->startBoth();
        $row->forceFill(['status' => 'unknown'])->save(); // CHECK пускает unknown
        $this->assertSame(PublicationStatus::Unknown, $row->fresh()->status);

        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('portal_publications')->insert([
            'listing_pin_id' => $this->pin->id, 'user_id' => $this->nino->id, 'portal' => $row->portal->value,
            'status' => 'queued', 'contact_name' => 'x', 'contact_phone' => 'y', 'payload' => '{}',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_mark_removed_journals(): void
    {
        $row = $this->startBoth()[0];

        $this->service()->markRemoved($row);

        $this->assertSame(PublicationStatus::Removed, $row->fresh()->status);
        $this->assertSame(1, Activity::query()->where('event', Journal::PORTAL_REMOVED)->count());
    }

    public function test_relations(): void
    {
        $row = $this->startBoth()[0];

        $this->assertTrue($row->pin->is($this->pin));
        $this->assertTrue($row->user->is($this->nino));
    }

    public function test_without_a_phone_nothing_is_queued(): void
    {
        $this->nino->phones()->delete();
        $draft = $this->draft(['contactPhone' => '']);
        $calls = [
            fn () => $this->service()->start($this->pin, $this->nino, [Portal::MyHome], $draft),
            fn () => $this->service()->saveDraft($this->pin, $this->nino, Portal::MyHome, $draft),
            fn () => $this->service()->saveAndPublish($this->pin, $this->nino, Portal::SsGe, $draft),
        ];

        foreach ($calls as $call) {
            try {
                $call();
                $this->fail('Rejection expected.');
            } catch (PortalRejected $e) {
                $this->assertSame(__('gshome.portals.start.no_phone'), $e->userMessage());
            }
        }

        $this->assertSame(0, PortalPublication::query()->count());
    }
}
