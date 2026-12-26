<?php

namespace Tests\Feature\Crm;

use App\Crm\Exceptions\CrmForbidden;
use App\Crm\Journal;
use App\Crm\Pins;
use App\Crm\Register;
use App\Enums\CommissionKind;
use App\Enums\Direction;
use App\Filament\Pages\ActivityPage;
use App\Filament\Pages\RegisterPage;
use App\Livewire\AgentDrive;
use App\Models\Company;
use App\Models\ListingObject;
use App\Models\ListingPin;
use App\Models\PortalPublication;
use App\Models\User;
use App\Portals\Portal;
use App\Portals\PublicationStatus;
use App\RealEstate\Listing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

/** Реестр объектов в работе (спека 2026-12-15-agreements-register). */
class RegisterTest extends TestCase
{
    use RefreshDatabase;

    private User $lead;

    private User $nino;

    private User $giorgi;

    private ListingObject $object;

    protected function setUp(): void
    {
        parent::setUp();
        $company = Company::factory()->create();
        $this->lead = User::factory()->teamLead($company, Direction::Rent)->create(['name' => 'Тимлид']);
        $this->nino = User::factory()->agent($this->lead)->create(['name' => 'Нино']);
        $this->giorgi = User::factory()->agent($this->lead)->create(['name' => 'Гиорги']);
        $this->object = ListingObject::factory()->create([
            'object_key' => 'l:41', 'listing_id' => 41, 'direction' => Direction::Rent,
            'external_id' => '31506098', 'address' => 'გორკის ქ. 13', 'owner_phone' => '+995599880027',
        ]);
    }

    public function test_taking_fills_address_owner_price_and_listing_snapshot(): void
    {
        $listing = Listing::fromApi(RealEstateFake::listing([
            'id' => 77, 'external_id' => '30054521', 'address' => 'ვაჟა-ფშაველას 15',
            'deal_type' => ['id' => 2, 'slug' => 'rent', 'title' => 'rent'],
        ]), 'ru');

        $pin = app(Pins::class)->take($listing, $this->nino);

        $this->assertSame('ვაჟა-ფშაველას 15', $pin->register_address);
        $this->assertNotNull($pin->owner_price);
        $this->assertSame('30054521', $pin->object->fresh()->external_id);
        $this->assertSame('ვაჟა-ფშაველას 15', $pin->object->fresh()->address);
    }

    public function test_edit_logs_each_changed_field_with_before_and_after(): void
    {
        $pin = $this->pin($this->nino, ['register_address' => 'გორკის ქ. 13', 'owner_price' => '950', 'owner_currency' => 'GEL']);

        app(Pins::class)->saveRegister($pin, [
            'register_address' => 'გორკის ქ. 13, ბ. 4',
            'owner_price' => '950', 'owner_currency' => 'GEL',
            'agreed_price' => '900', 'agreed_currency' => 'GEL',
            'commission_kind' => CommissionKind::Percent->value, 'commission_percent' => 100,
        ], $this->nino);

        $pin->refresh();
        $this->assertSame('გორკის ქ. 13, ბ. 4', $pin->register_address);
        $this->assertSame('900.00', $pin->agreed_price);
        $this->assertNotNull($pin->agreed_at);
        $this->assertSame('გორკის ქ. 13', $this->object->fresh()->address, 'адрес объявления не меняется');

        $log = Activity::query()->where('event', Journal::PIN_REGISTER_EDITED)->sole();
        $changes = $log->properties->get('changes');
        $this->assertSame(['გორკის ქ. 13', 'გორკის ქ. 13, ბ. 4'], $changes['register_address']);
        $this->assertSame([null, '900'], $changes['agreed_price']);
        $this->assertSame([null, 'percent'], $changes['commission_kind']);
        $this->assertArrayNotHasKey('owner_price', $changes, 'не изменилось — не пишется');
        $this->assertSame($this->nino->id, $log->causer_id);
    }

    public function test_saving_without_changes_writes_nothing(): void
    {
        $pin = $this->pin($this->nino, ['register_address' => 'X', 'owner_price' => '500', 'owner_currency' => 'USD']);
        app(Pins::class)->saveRegister($pin, ['register_address' => 'X', 'owner_price' => '500.00', 'owner_currency' => 'USD'], $this->nino);

        $this->assertSame(0, Activity::query()->where('event', Journal::PIN_REGISTER_EDITED)->count());
    }

    public function test_team_lead_edits_for_the_agent_but_another_agent_cannot(): void
    {
        $pin = $this->pin($this->nino);

        app(Pins::class)->saveRegister($pin, ['register_address' => 'Тимлид поправил'], $this->lead);
        $this->assertSame('Тимлид поправил', $pin->fresh()->register_address);

        $this->expectException(CrmForbidden::class);
        app(Pins::class)->saveRegister($pin->fresh(), ['register_address' => 'чужой'], $this->giorgi);
    }

    public function test_agent_sees_only_own_rows_and_lead_sees_the_team(): void
    {
        $mine = $this->pin($this->nino);
        $theirs = $this->pin($this->giorgi);

        $this->assertSame([$mine->id], Register::query($this->nino)->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$mine->id, $theirs->id], Register::query($this->lead)->pluck('id')->all());
    }

    public function test_object_page_agreement_save_logs_changes_too(): void
    {
        $pin = $this->pin($this->nino);
        app(Pins::class)->saveAgreement($pin, [
            'agreed_price' => '800', 'agreed_currency' => 'GEL',
            'commission_kind' => CommissionKind::Percent->value, 'commission_percent' => 50,
        ], $this->nino);

        $changes = Activity::query()->where('event', Journal::PIN_AGREEMENT_SAVED)->sole()->properties->get('changes');
        $this->assertSame([null, '800'], $changes['agreed_price']);
    }

    public function test_clearing_the_agreement_keeps_the_owner_price(): void
    {
        $pin = $this->pin($this->nino, ['owner_price' => '950', 'owner_currency' => 'GEL']);
        $pins = app(Pins::class);
        $pins->saveAgreement($pin, [
            'agreed_price' => '900', 'agreed_currency' => 'GEL', 'owner_price' => '950',
            'commission_kind' => CommissionKind::Percent->value, 'commission_percent' => 100,
        ], $this->nino);
        $pins->saveAgreement($pin->fresh(), [], $this->nino);

        $pin->refresh();
        $this->assertNull($pin->agreed_price);
        $this->assertSame('950.00', $pin->owner_price);
    }

    public function test_export_row_has_the_client_columns(): void
    {
        $pin = $this->pin($this->nino, ['register_address' => 'გორკის ქ. 13', 'owner_price' => '950', 'owner_currency' => 'GEL']);
        app(Pins::class)->saveRegister($pin, [
            'register_address' => 'გორკის ქ. 13', 'owner_price' => '950', 'owner_currency' => 'GEL',
            'agreed_price' => '900', 'agreed_currency' => 'GEL',
            'commission_kind' => CommissionKind::PercentMonths->value, 'commission_percent' => 50, 'commission_months' => 6,
        ], $this->nino);

        $row = Register::exportRow(Register::query($this->lead)->sole());

        $this->assertCount(count(Register::exportHeader()), $row);
        $this->assertSame('31506098', $row[5]);
        $this->assertSame('+995599880027', $row[6]);
        $this->assertSame('950 ₾', $row[9]);
        $this->assertSame('900 ₾', $row[10]);
        $this->assertSame('6 мес. 50%', $row[11]);
        $this->assertSame('Нино', $row[12]);
    }

    public function test_page_renders_for_agent_and_lead_and_exports_excel(): void
    {
        $this->pin($this->nino, ['register_address' => 'გორკის ქ. 13']);

        $this->actingAs($this->nino);
        Livewire::test(RegisterPage::class)->assertOk()->assertSee('გორკის ქ. 13');

        $this->actingAs($this->lead);
        Livewire::test(RegisterPage::class)->assertOk()->assertSee('Нино')
            ->callTableAction('export')->assertFileDownloaded('drive-'.now('Asia/Tbilisi')->format('Y-m-d').'.xlsx');
    }

    public function test_portal_column_shows_only_the_listing_number(): void
    {
        $pin = $this->pin($this->nino);
        PortalPublication::query()->create([
            'listing_pin_id' => $pin->id, 'user_id' => $this->nino->id, 'portal' => Portal::MyHome,
            'status' => PublicationStatus::Published, 'external_number' => '27051074', 'published_at' => now(),
            'contact_name' => 'Нино', 'contact_phone' => '+995555000000',
            'payload' => ['currency' => 'GEL', 'priceGel' => 382743],
        ]);

        $this->actingAs($this->lead);
        Livewire::test(RegisterPage::class)
            ->assertSeeHtml('data-copy-portal-number="27051074"');
    }

    public function test_activity_page_shows_only_the_chosen_persons_drive(): void
    {
        $pin = $this->pin($this->nino);
        app(Pins::class)->saveRegister($pin, [
            'register_address' => 'Адрес Нино', 'agreed_price' => '900', 'agreed_currency' => 'GEL',
            'commission_kind' => CommissionKind::Percent->value, 'commission_percent' => 50,
        ], $this->nino);
        $other = $this->pin($this->giorgi, ['register_address' => 'Адрес Гиорги']);
        $today = now('Asia/Tbilisi')->toDateString();
        PortalPublication::query()->create([
            'listing_pin_id' => $pin->id, 'user_id' => $this->nino->id, 'portal' => Portal::MyHome,
            'status' => PublicationStatus::Published, 'external_number' => '27051074', 'published_at' => now(),
            'contact_name' => 'Нино', 'contact_phone' => '+995555000000', 'payload' => [],
        ]);

        $this->actingAs($this->lead);
        Livewire::test(ActivityPage::class)->call('openDay', $this->nino->id)->assertSee('Драйв: взято в работу за день');
        Livewire::test(AgentDrive::class, ['person' => $this->nino->id, 'day' => $today])
            ->assertCanSeeTableRecords([$pin])->assertCanNotSeeTableRecords([$other])
            ->assertSee('Адрес Нино')->assertSee('27051074')->assertSee('900 ₾')
            ->assertSee('Взято в работу: 1 · выложено на порталы: 1 · есть договорная цена: 1');

        // Чужого человека не видно, даже если подставить его номер.
        $this->actingAs($this->giorgi);
        Livewire::test(AgentDrive::class, ['person' => $this->nino->id, 'day' => $today])->assertCanNotSeeTableRecords([$pin]);
    }

    /** Взятое после 20:00 уходило в завтрашний день: граница шла в базу в UTC без пояса (21.12.2026). */
    public function test_day_filter_keeps_the_evening_in_its_own_day(): void
    {
        $this->travelTo(now('Asia/Tbilisi')->startOfDay()->setTime(21, 30));
        $yesterday = $this->pin($this->nino);
        $this->travel(1)->days();
        $second = ListingObject::factory()->create(['object_key' => 'l:42', 'listing_id' => 42, 'direction' => Direction::Rent]);
        $today = $this->pin($this->nino, ['listing_id' => 42, 'pin_key' => 'l:42', 'object_id' => $second->id]);
        $ids = fn (string $day): array => Register::query($this->lead, ['agent' => $this->nino->id, 'from' => $day, 'until' => $day])->pluck('listing_pins.id')->all();

        $this->assertSame([$today->id], $ids(now('Asia/Tbilisi')->toDateString()));
        $this->assertSame([$yesterday->id], $ids(now('Asia/Tbilisi')->subDay()->toDateString()));
    }

    public function test_activity_page_drive_follows_the_chosen_day(): void
    {
        $this->travelTo(now('Asia/Tbilisi')->setTime(12, 0));
        $this->travel(-1)->days();
        $old = $this->pin($this->nino, ['register_address' => 'Взят вчера']);
        $this->travel(1)->days();
        $today = now('Asia/Tbilisi')->toDateString();
        $yesterday = now('Asia/Tbilisi')->subDay()->toDateString();

        $this->actingAs($this->lead);
        Livewire::test(AgentDrive::class, ['person' => $this->nino->id, 'day' => $today])->assertCanNotSeeTableRecords([$old]);
        Livewire::test(AgentDrive::class, ['person' => $this->nino->id, 'day' => $yesterday])->assertCanSeeTableRecords([$old]);

        Livewire::test(ActivityPage::class)->call('openDay', $this->nino->id)->assertDontSee('Взят вчера')
            ->set('day', $yesterday)->assertSee('Взят вчера')
            ->call('shiftDay', 1)->assertSet('day', $today)->assertDontSee('Взят вчера')
            ->call('shiftDay', 1)->assertSet('day', $today)
            ->set('day', '')->assertSet('day', $today)
            ->set('day', 'мусор')->assertSet('day', $today)
            ->set('day', '2020-01-01')->assertSet('day', now('Asia/Tbilisi')->subDays(30)->toDateString());
    }

    public function test_lead_groups_go_by_latest_taking_and_rows_stay_together(): void
    {
        $other = ListingObject::factory()->create(['object_key' => 'l:42', 'listing_id' => 42, 'direction' => Direction::Rent]);
        $first = $this->pin($this->nino);
        $this->travel(1)->days();
        $middle = ListingPin::query()->create([
            'listing_id' => 42, 'pin_key' => 'l:42', 'direction' => Direction::Rent, 'user_id' => $this->nino->id,
            'status' => ListingPin::ACTIVE, 'object_id' => $other->id, 'last_activity_at' => now(),
        ]);
        $this->travel(1)->days();
        $second = $this->pin($this->giorgi);

        $this->actingAs($this->lead);
        // У первого объекта самое свежее взятие ($second) — его группа выше, хотя объект старше.
        Livewire::test(RegisterPage::class)->assertCanSeeTableRecords([$second, $first, $middle], inOrder: true);
    }

    /** @param  array<string, mixed>  $attributes */
    private function pin(User $user, array $attributes = []): ListingPin
    {
        return ListingPin::query()->create([
            'listing_id' => 41, 'pin_key' => 'l:41', 'direction' => Direction::Rent,
            'user_id' => $user->id, 'status' => ListingPin::ACTIVE, 'object_id' => $this->object->id,
            'last_activity_at' => now(),
            ...$attributes,
        ]);
    }

    /** Select «Комиссия» отдаёт enum: поля процента не прятались и сохранение не падало (Bugsnag 18.12). */
    public function test_register_edit_through_the_form_saves_commission(): void
    {
        $pin = $this->pin($this->nino, ['register_address' => 'გორკის ქ. 13', 'owner_price' => '950', 'owner_currency' => 'GEL']);
        $this->actingAs($this->nino);

        Livewire::test(RegisterPage::class)
            ->callTableAction('edit', $pin, data: [
                'register_address' => 'გორკის ქ. 13', 'owner_price' => '950', 'owner_currency' => 'GEL',
                'agreed_price' => '900', 'agreed_currency' => 'GEL', 'commission_kind' => 'percent', 'commission_percent' => 50,
            ])
            ->assertHasNoTableActionErrors();

        $this->assertSame(CommissionKind::Percent, $pin->fresh()->commission_kind);
        $this->assertSame(50, $pin->fresh()->commission_percent);
    }
}
