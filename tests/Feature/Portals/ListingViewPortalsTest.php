<?php

namespace Tests\Feature\Portals;

use App\Crm\Pins;
use App\Enums\Direction;
use App\Enums\PhoneKind;
use App\Filament\Pages\ListingView;
use App\Filament\Pages\MyPortals;
use App\Jobs\PortalAction;
use App\Jobs\PublishAfterRefresh;
use App\Jobs\WriteListingSheetRow;
use App\Models\Company;
use App\Models\ListingPin;
use App\Models\Phone;
use App\Models\PortalAccount;
use App\Models\PortalPublication;
use App\Models\User;
use App\Portals\ListingDraft;
use App\Portals\Portal;
use App\Portals\PortalAccountStatus;
use App\Portals\PortalListing;
use App\Portals\Publications;
use App\Portals\PublicationStatus;
use App\RealEstate\Collector\BindingStatus;
use App\RealEstate\Listing;
use Filament\Actions\Action;
use Filament\Actions\Testing\TestAction;
use Filament\Schemas\Components\Text;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Sheets\ListingSheetTest;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

class ListingViewPortalsTest extends TestCase
{
    use RefreshDatabase;

    private User $lead;

    private User $nino;

    private ListingPin $pin;

    protected function setUp(): void
    {
        parent::setUp();
        // Выгрузка в Google выключена с 15.12.2026; эти тесты проверяют её саму.
        config(['services.google_sheets.enabled' => true]);
        RealEstateFake::configure();
        Queue::fake();
        $this->lead = User::factory()->teamLead(Company::factory()->create(), Direction::Sale)->create(['name' => 'Lead Levan']);
        $this->nino = User::factory()->agent($this->lead)->create(['name' => 'Agent Nino']);
        Phone::factory()->heldBy($this->nino)->create(['number' => '+995555000111', 'kind' => PhoneKind::Personal]);
        RealEstateFake::fake(cards: [13 => RealEstateFake::listing(['building_status_slug' => 'new_building', 'description' => ['ru' => 'Описание звоните 555123456']])]);
        $this->pin = app(Pins::class)->take(Listing::fromApi(RealEstateFake::listing(), 'ru'), $this->nino);
        // Без сотрудничества окно публикации не отправить; пустое — отдельные тесты ниже.
        $this->pin->update(['agreed_at' => now(), 'agreed_by' => $this->nino->id, 'agreed_price' => 90000, 'agreed_currency' => 'USD', 'commission_kind' => 'percent', 'commission_percent' => 3]);
    }

    private function account(User $user, Portal $portal, PortalAccountStatus $status = PortalAccountStatus::Ok): PortalAccount
    {
        return PortalAccount::query()->where('user_id', $user->id)->where('portal', $portal->value)->first()
            ?? PortalAccount::factory()->portal($portal)->status($status)->create(['user_id' => $user->id]);
    }

    /** @param  array<string, mixed>  $o */
    private function row(Portal $portal, PublicationStatus $status, array $o = []): PortalPublication
    {
        $draft = new ListingDraft(
            'sale', 'apartment', 'tbilisi', 'Vake', '12', 'Chavchavadze', '5', 41.7, 44.8, 80.0, 3, 2, 4, 9, 'white_frame', null,
            100000.0, 37000.0, 'USD', 'Nice flat', ['https://p.test/a.jpg', 'https://p.test/b.jpg'], [], 'Agent Nino', '555000111',
        );

        return PortalPublication::query()->create($o + [
            'listing_pin_id' => $this->pin->id, 'user_id' => $this->nino->id, 'portal_account_id' => $this->account($this->nino, $portal)->id,
            'portal' => $portal, 'status' => $status, 'contact_name' => 'Agent Nino', 'contact_phone' => '555000111',
            'payload' => $draft->toArray(), 'draft_id' => $status === PublicationStatus::Draft ? 'D1' : null,
            'external_id' => $status === PublicationStatus::Published ? 'EXT1' : null,
        ]);
    }

    private function page(?User $as = null): Testable
    {
        $this->actingAs($as ?? $this->nino);

        return Livewire::test(ListingView::class, ['listing' => 13]);
    }

    private function mountedAction(Testable $page): Action
    {
        $view = $page->instance();
        $this->assertInstanceOf(ListingView::class, $view);
        $action = $view->getMountedAction();
        $this->assertInstanceOf(Action::class, $action);

        return $action;
    }

    private function portalArgs(string $name, string $portal): TestAction
    {
        return TestAction::make($name)->arguments(['portal' => $portal]);
    }

    public function test_failed_sheet_row_shows_the_warning_and_retry_queues_the_write(): void
    {
        // Спека 09.12 Google Sheets: «в таблицу не записалось» на карточке и «Записать в таблицу».
        ListingSheetTest::fakeCredentials();
        $this->nino->company?->update(['google_spreadsheet_id' => '1AbCsheet']);
        $row = $this->row(Portal::MyHome, PublicationStatus::Published, ['sheet_error' => 'failed']);

        $this->page()
            ->assertSee(__('gshome.portals.card.sheet_failed'))
            ->assertSeeHtml("mountAction('portalSheetRetry', { portal: 'myhome' })")
            ->callAction($this->portalArgs('portalSheetRetry', 'myhome'));

        Queue::assertPushed(WriteListingSheetRow::class, fn (WriteListingSheetRow $j): bool => $j->publicationId === $row->id);
    }

    public function test_written_sheet_row_offers_no_retry(): void
    {
        ListingSheetTest::fakeCredentials();
        $this->nino->company?->update(['google_spreadsheet_id' => '1AbCsheet']);
        $this->row(Portal::MyHome, PublicationStatus::Published, ['sheet_row_at' => now()]);

        $this->page()
            ->assertSee(__('gshome.portals.card.sheet_written'))
            ->assertDontSeeHtml("mountAction('portalSheetRetry'");
    }

    public function test_section_is_hidden_when_viewer_cannot_manage_the_pin(): void
    {
        $other = User::factory()->teamLead(Company::factory()->create(), Direction::Sale)->create();

        $this->page($other)->assertDontSeeHtml('data-portals-section');
        $this->page()->assertSeeHtml('data-portals-section')->assertSee('MyHome')->assertSee('ss.ge');
    }

    public function test_without_account_shows_connect_link(): void
    {
        $this->page()
            ->assertSee(__('gshome.portals.start.no_account', ['portal' => 'MyHome']))
            ->assertSeeHtml('href="'.MyPortals::getUrl().'"');
    }

    public function test_save_draft_opens_form_prefilled_without_owner_phone_and_queues_job(): void
    {
        $this->account($this->nino, Portal::MyHome);

        $page = $this->page()
            ->mountAction('portalSaveDraft', ['portal' => 'myhome'])
            ->assertActionDataSet(fn (array $state): bool => ! str_contains($state['description'], '555123456')
                && $state['currency'] === 'GEL' && count($state['photos']) === 1);
        $page->callMountedAction()->assertHasNoActionErrors();

        $row = PortalPublication::query()->sole();
        $this->assertSame(PublicationStatus::Queued, $row->status);
        $this->assertSame(PortalAction::SAVE_DRAFT, $row->action);
        Queue::assertPushed(PortalAction::class);
    }

    public function test_save_draft_uses_edited_values_and_photo_order(): void
    {
        // Фото можно только переставлять и убирать из того, что уже есть в нашей копии или в объявлении.
        $this->row(Portal::MyHome, PublicationStatus::Failed);

        $this->page()->callAction($this->portalArgs('portalSaveDraft', 'myhome'), [
            'priceGel' => 2200, 'priceUsd' => 800, 'currency' => 'USD', 'description' => 'Новый текст',
            'photos' => [['url' => 'https://p.test/b.jpg'], ['url' => 'https://p.test/a.jpg']],
        ])->assertHasNoActionErrors();

        $payload = PortalPublication::query()->sole()->payload;
        $this->assertSame('USD', $payload['currency']);
        $this->assertSame('Новый текст', $payload['description']);
        $this->assertSame(['https://p.test/b.jpg', 'https://p.test/a.jpg'], $payload['photoUrls']);
        $this->assertSame('Agent Nino', $payload['contactName']);
    }

    public function test_window_remembers_only_the_place_fields_the_agent_changed(): void
    {
        $this->row(Portal::MyHome, PublicationStatus::Failed);

        $this->page()->callAction($this->portalArgs('portalSaveDraft', 'myhome'), ['street' => 'Агентская улица'])
            ->assertHasNoActionErrors();

        $this->assertSame(['street'], PortalPublication::query()->sole()->payload['agentEdited']);
    }

    public function test_old_row_without_a_newer_field_gets_it_from_real_estate_and_keeps_edits(): void
    {
        $row = $this->row(Portal::MyHome, PublicationStatus::Failed);
        $old = $row->payload;
        unset($old['lat']); // строка сохранена до появления поля
        $old['yardArea'] = null; // или с пустым значением: свежая карточка всё равно главнее
        $row->forceFill(['payload' => $old])->save();

        $this->page()->callAction($this->portalArgs('portalSaveDraft', 'myhome'))->assertHasNoActionErrors();

        $payload = PortalPublication::query()->sole()->payload;
        $this->assertSame(41.71, (float) $payload['lat']); // из карточки Real Estate
        $this->assertArrayHasKey('yardArea', $payload);
        $this->assertSame('Nice flat', $payload['description']); // правка прежней строки сохранена
    }

    public function test_twenty_photos_pass_and_twenty_one_are_rejected(): void
    {
        $urls = array_map(fn (int $i): string => "https://p.test/{$i}.jpg", range(1, 21));
        $row = $this->row(Portal::MyHome, PublicationStatus::Removed);
        $row->update(['payload' => array_replace($row->payload, ['photoUrls' => array_slice($urls, 0, 20)])]);
        $photo = fn (int $count): array => array_map(fn (string $url): array => ['url' => $url], array_slice($urls, 0, $count));

        $this->page()->callAction($this->portalArgs('portalSaveDraft', 'myhome'), [
            'priceGel' => 100, 'priceUsd' => 40, 'currency' => 'GEL', 'description' => 'x', 'photos' => $photo(21),
        ])->assertHasActionErrors(['photos']);

        $this->page()->callAction($this->portalArgs('portalSaveDraft', 'myhome'), [
            'priceGel' => 100, 'priceUsd' => 40, 'currency' => 'GEL', 'description' => 'x', 'photos' => $photo(20),
        ])->assertHasNoActionErrors();
        $this->assertCount(20, PortalPublication::query()->sole()->payload['photoUrls']);
    }

    public function test_photo_url_outside_our_copy_and_listing_is_rejected(): void
    {
        $this->account($this->nino, Portal::MyHome);

        $this->page()->callAction($this->portalArgs('portalSaveDraft', 'myhome'), [
            'priceGel' => 100, 'priceUsd' => 40, 'currency' => 'GEL', 'description' => 'x', 'photos' => [['url' => 'http://169.254.169.254/latest']],
        ])->assertHasActionErrors(['photos']);

        $this->assertSame(0, PortalPublication::query()->count());
    }

    public function test_service_refusal_is_shown_as_notification(): void
    {
        // Учётка есть, но вход не проходит: сервис отказывает текстом.
        $this->account($this->nino, Portal::MyHome, PortalAccountStatus::AuthFailed);

        $this->page()->callAction($this->portalArgs('portalSaveDraft', 'myhome'), [
            'priceGel' => 100, 'priceUsd' => 40, 'currency' => 'GEL', 'description' => 'x', 'photos' => [],
        ])->assertNotified();
        $this->assertSame(0, PortalPublication::query()->count());
    }

    public function test_status_chips(): void
    {
        $this->row(Portal::MyHome, PublicationStatus::Published, ['external_number' => '26671397', 'external_url' => 'https://www.myhome.ge/pr/26671397/']);
        $this->row(Portal::SsGe, PublicationStatus::Draft);

        $this->page()
            ->assertSee('Опубликовано · №26671397')
            ->assertSeeHtml('href="https://www.myhome.ge/pr/26671397/"')
            ->assertSee('Черновик');
    }

    public function test_other_statuses_and_action_texts(): void
    {
        $this->row(Portal::MyHome, PublicationStatus::Unknown);
        $this->row(Portal::SsGe, PublicationStatus::Failed, ['error' => 'Портал отказал']);
        $this->page()->assertSee('Исход неизвестен')->assertSee('Портал отказал');

        // Снятое на портале объявление (был external_id) — «Снято на портале»; удалённый черновик — без подписи.
        PortalPublication::query()->update(['status' => PublicationStatus::Removed, 'error' => null]);
        PortalPublication::query()->where('portal', 'myhome')->update(['external_id' => 'EXT1']);
        $this->page()->assertSeeTextInOrder(['MyHome', 'Снято на портале', 'ss.ge']);
        PortalPublication::query()->where('portal', 'myhome')->update(['external_id' => null]);
        $this->page()->assertDontSee('Снято на портале');

        PortalPublication::query()->where('portal', 'myhome')->update(['status' => PublicationStatus::Draft, 'action' => PortalAction::PUBLISH]);
        $this->page()->assertSee('публикуем…');
    }

    public function test_ssge_published_row_does_not_show_portal_draft_state(): void
    {
        $this->row(Portal::SsGe, PublicationStatus::Published, ['portal_state' => ['status' => 'draft', 'fields' => [], 'photoCount' => 2, 'number' => null, 'url' => null], 'synced_at' => now()]);
        $this->page()->assertDontSee('Черновик');

        PortalPublication::query()->update(['portal_state' => ['status' => 'moderation', 'fields' => [], 'photoCount' => 2, 'number' => null, 'url' => null]]);
        $this->page()->assertSee('На модерации');
    }

    public function test_poll_only_while_an_action_runs(): void
    {
        $row = $this->row(Portal::MyHome, PublicationStatus::Draft);
        $this->page()->assertDontSeeHtml('wire:poll.5s');

        $row->forceFill(['action' => PortalAction::PULL])->save();
        $this->page()->assertSeeHtml('wire:poll.5s');
    }

    public function test_diff_block_lists_fields_and_accept_changes_chosen_only(): void
    {
        $row = $this->row(Portal::MyHome, PublicationStatus::Published);
        $state = new PortalListing('active', ['priceGel' => 2200.0, 'description' => 'Portal text'], 3, '1', null);
        $row->forceFill(['portal_state' => $state->toArray(), 'synced_at' => now(), 'diff' => [
            'priceGel' => ['ours' => 100000.0, 'portal' => 2200.0], 'description' => ['ours' => 'Nice flat', 'portal' => 'Portal text'], 'photoCount' => ['ours' => 2, 'portal' => 3],
        ]])->save();

        $page = $this->page()
            ->assertSee('На портале другое')
            ->assertSee('Число фото')
            ->assertSee('Принять с портала')
            ->assertSee('Отправить наше на портал');

        $page->set('acceptFields.myhome', ['description'])->call('portalAccept', 'myhome');

        $payload = $row->refresh()->payload;
        $this->assertSame('Portal text', $payload['description']);
        $this->assertSame(100000.0, (float) $payload['priceGel']);
        $this->assertSame(['https://p.test/a.jpg', 'https://p.test/b.jpg'], $payload['photoUrls']);
    }

    public function test_accept_without_chosen_fields_asks_to_choose(): void
    {
        $row = $this->row(Portal::MyHome, PublicationStatus::Published, ['portal_state' => ['status' => 'active', 'fields' => ['priceGel' => 1.0], 'photoCount' => 2, 'number' => null, 'url' => null], 'diff' => ['priceGel' => ['ours' => 100000.0, 'portal' => 1.0]]]);

        $this->page()->call('portalAccept', 'myhome')->assertNotified(__('gshome.portals.card.no_fields'));
        $this->assertSame(100000.0, (float) $row->refresh()->payload['priceGel']);
    }

    public function test_accept_photo_count_is_refused(): void
    {
        $row = $this->row(Portal::MyHome, PublicationStatus::Published, ['portal_state' => ['status' => 'active', 'fields' => [], 'photoCount' => 5, 'number' => null, 'url' => null], 'diff' => ['photoCount' => ['ours' => 2, 'portal' => 5]]]);

        $this->page()->set('acceptFields.myhome', ['photoCount'])->call('portalAccept', 'myhome')->assertNotified(__('gshome.portals.card.invalid'));
        $this->assertCount(2, $row->refresh()->payload['photoUrls']);
    }

    public function test_push_ours_queues_job(): void
    {
        $row = $this->row(Portal::MyHome, PublicationStatus::Published);

        $this->page()->callAction($this->portalArgs('portalPush', 'myhome'));

        $this->assertSame(PortalAction::PUSH, $row->refresh()->action);
    }

    public function test_pull_queues_job(): void
    {
        $row = $this->row(Portal::MyHome, PublicationStatus::Published);

        $this->page()->callAction($this->portalArgs('portalPull', 'myhome'));

        $this->assertSame(PortalAction::PULL, $row->refresh()->action);
    }

    public function test_edit_changes_only_our_copy(): void
    {
        $row = $this->row(Portal::MyHome, PublicationStatus::Published);

        $this->page()->callAction($this->portalArgs('portalEdit', 'myhome'), [
            'priceGel' => 1, 'priceUsd' => 9000, 'currency' => 'USD', 'description' => 'Edited', 'photos' => [['url' => 'https://p.test/b.jpg']],
        ])->assertHasNoActionErrors();

        $row->refresh();
        $this->assertSame('Edited', $row->payload['description']);
        $this->assertSame(['https://p.test/b.jpg'], $row->payload['photoUrls']);
        $this->assertNull($row->action);
        Queue::assertNothingPushed();
    }

    public function test_unsent_edit_is_flagged(): void
    {
        $row = $this->row(Portal::MyHome, PublicationStatus::Published);
        $this->page()->assertDontSee('Наше изменено, не отправлено');

        app(Publications::class)->editOurs($row, $this->nino, ListingDraft::fromArray([...$row->payload, 'description' => 'Changed']));

        $this->page()->assertSee('Наше изменено, не отправлено');
    }

    public function test_discard_draft_needs_confirmation(): void
    {
        $row = $this->row(Portal::SsGe, PublicationStatus::Draft);

        $page = $this->page()->mountAction('portalDiscard', ['portal' => 'ssge']);
        $this->assertNull($row->refresh()->action);
        $this->assertTrue($this->mountedAction($page)->isConfirmationRequired());

        $page->callMountedAction();
        $this->assertSame(PortalAction::DELETE_DRAFT, $row->refresh()->action);
    }

    public function test_publish_needs_confirmation(): void
    {
        $row = $this->row(Portal::SsGe, PublicationStatus::Draft);

        $page = $this->page()->mountAction('portalPublish', ['portal' => 'ssge']);
        $this->assertNull($row->refresh()->action);
        $this->assertTrue($this->mountedAction($page)->isConfirmationRequired());

        $page->callMountedAction();
        $this->assertSame(PortalAction::PUBLISH, $row->refresh()->action);
    }

    public function test_unknown_without_external_id_offers_dismiss_and_does_not_mention_a_hidden_pull(): void
    {
        $row = $this->row(Portal::MyHome, PublicationStatus::Unknown);

        $page = $this->page()
            ->assertSee(__('gshome.portals.card.status.unknown'))
            ->assertDontSee('Подтянуть данные')
            ->assertSee('На портале его нет — снять')
            ->mountAction('portalDismiss', ['portal' => 'myhome']);
        $this->assertTrue($this->mountedAction($page)->isConfirmationRequired());
        $this->assertSame(PublicationStatus::Unknown, $row->refresh()->status);

        $page->callMountedAction()->assertNotified(__('gshome.portals.card.dismissed'));
        $row->refresh();
        $this->assertSame(PublicationStatus::Removed, $row->status);
        $this->assertNull($row->action);
        Queue::assertNothingPushed(); // портал не трогаем
    }

    public function test_dismiss_is_offered_even_when_the_author_account_is_erased(): void
    {
        $row = $this->row(Portal::MyHome, PublicationStatus::Unknown);
        $this->account($this->nino, Portal::MyHome)->delete();

        $this->page($this->lead)
            ->assertSee('Учётка агента Agent Nino на MyHome не подключена')
            ->assertSee('На портале его нет — снять')
            ->callAction($this->portalArgs('portalDismiss', 'myhome'));

        $this->assertSame(PublicationStatus::Removed, $row->refresh()->status);
    }

    public function test_changed_account_credentials_block_the_row_with_text(): void
    {
        $account = $this->account($this->nino, Portal::MyHome);
        $this->row(Portal::MyHome, PublicationStatus::Published, ['account_login' => $account->login]);
        $account->forceFill(['login' => 'other-login@example.test'])->save();

        $this->page()
            ->assertSee(__('gshome.portals.action.account_changed', ['name' => 'Agent Nino', 'portal' => 'MyHome']))
            ->assertDontSee('Подтянуть данные');
    }

    public function test_dismiss_is_not_offered_for_published(): void
    {
        $this->row(Portal::MyHome, PublicationStatus::Published);

        $this->page()->assertDontSee('На портале его нет — снять');
    }

    public function test_buttons_hidden_while_action_runs(): void
    {
        $this->row(Portal::MyHome, PublicationStatus::Draft, ['action' => PortalAction::SAVE_DRAFT]);

        $this->page()->assertSee('сохраняем…')->assertDontSee('Удалить черновик');
    }

    public function test_erased_author_account_blocks_actions_with_text(): void
    {
        $row = $this->row(Portal::MyHome, PublicationStatus::Published);
        $this->account($this->nino, Portal::MyHome)->delete();

        // Тимлид вправе вести объект своего агента, но учётка автора стёрта: действий нет, есть текст.
        $this->page($this->lead)
            ->assertSee('Учётка агента Agent Nino на MyHome не подключена')
            ->assertDontSee('Подтянуть данные');
        $this->assertNull($row->refresh()->action);
    }

    public function test_owner_phone_pasted_into_description_is_scrubbed_on_submit(): void
    {
        $this->account($this->nino, Portal::MyHome);

        $this->page()->callAction($this->portalArgs('portalSaveDraft', 'myhome'), [
            'priceGel' => 100, 'priceUsd' => 40, 'currency' => 'GEL', 'description' => 'Звоните 555 123 456 или +995 555 123 456 сегодня',
            'photos' => [['url' => 'https://re.test/storage/1.webp']],
        ])->assertHasNoActionErrors()->assertNotified(__('gshome.portals.card.scrubbed'));

        $this->assertStringNotContainsString('123', PortalPublication::query()->sole()->payload['description']);
    }

    public function test_accepting_portal_description_scrubs_owner_phone(): void
    {
        $row = $this->row(Portal::MyHome, PublicationStatus::Published);
        $state = new PortalListing('active', ['description' => 'Текст, звоните 555123456'], 2, '1', null);
        $row->forceFill(['portal_state' => $state->toArray(), 'synced_at' => now(), 'diff' => ['description' => ['ours' => 'Nice flat', 'portal' => 'x']]])->save();

        $this->page()->set('acceptFields.myhome', ['description'])->call('portalAccept', 'myhome')->assertNotified(__('gshome.portals.card.scrubbed'));

        $this->assertStringNotContainsString('555123456', $row->refresh()->payload['description']);
        $this->assertStringContainsString('Текст', $row->payload['description']);
    }

    public function test_failed_row_offers_one_press_publish_from_the_viewers_account(): void
    {
        // Решение 01.12.2026 (A): после ошибки — «Опубликовать» одним нажатием с учётки нажавшего, как новый черновик.
        // Прежний повтор с учётки строки ушёл: у failed-строки черновика на портале нет, повторять нечего.
        $this->row(Portal::MyHome, PublicationStatus::Failed, ['error' => 'boom']);
        $this->page($this->lead)->assertSee(__('gshome.portals.start.no_account', ['portal' => 'MyHome']));

        Phone::factory()->heldBy($this->lead)->create(['number' => '+995555000222', 'kind' => PhoneKind::Personal]);
        $this->account($this->lead, Portal::MyHome);
        $this->page($this->lead)->assertSeeHtml("mountAction('portalPublishNew', { portal: 'myhome' })")
            ->assertDontSeeHtml("mountAction('portalPublish', { portal: 'myhome' })");
    }

    public function test_ours_changed_flag_survives_a_pull_and_is_cleared_by_push_success(): void
    {
        $row = $this->row(Portal::MyHome, PublicationStatus::Published);
        $service = app(Publications::class);
        $service->editOurs($row, $this->nino, ListingDraft::fromArray([...$row->payload, 'description' => 'Changed']));
        $service->pulled($row->refresh(), new PortalListing('active', ['description' => 'Portal'], 2, '1', null), $this->nino);

        $this->page()->assertSee('Наше изменено, не отправлено')->assertSee('Отправить наше на портал');

        $service->pushed($row->refresh(), $this->nino);
        $this->page()->assertDontSee('Наше изменено, не отправлено');
    }

    public function test_accept_sets_ours_changed_flag(): void
    {
        $row = $this->row(Portal::MyHome, PublicationStatus::Published, ['portal_state' => ['status' => 'active', 'fields' => ['priceGel' => 5.0], 'photoCount' => 2, 'number' => null, 'url' => null], 'diff' => ['priceGel' => ['ours' => 100000.0, 'portal' => 5.0]]]);

        $this->page()->set('acceptFields.myhome', ['priceGel'])->call('portalAccept', 'myhome');

        $this->assertNotNull($row->refresh()->ours_changed_at);
    }

    public function test_duplicate_photo_urls_are_rejected(): void
    {
        $this->row(Portal::MyHome, PublicationStatus::Failed);

        $this->page()->callAction($this->portalArgs('portalSaveDraft', 'myhome'), [
            'priceGel' => 100, 'priceUsd' => 40, 'currency' => 'GEL', 'description' => 'x',
            'photos' => [['url' => 'https://p.test/a.jpg'], ['url' => 'https://p.test/a.jpg']],
        ])->assertHasActionErrors(['photos']);
    }

    public function test_viewer_who_cannot_manage_the_pin_cannot_call_actions_by_hand(): void
    {
        $row = $this->row(Portal::MyHome, PublicationStatus::Published, ['portal_state' => ['status' => 'active', 'fields' => ['priceGel' => 5.0], 'photoCount' => 2, 'number' => null, 'url' => null], 'diff' => ['priceGel' => ['ours' => 100000.0, 'portal' => 5.0]]]);
        $other = User::factory()->teamLead(Company::factory()->create(), Direction::Sale)->create();
        $this->account($other, Portal::MyHome);

        $page = $this->page($other);
        $page->call('mountAction', 'portalPull', ['portal' => 'myhome'])->call('callMountedAction');
        $page->set('acceptFields.myhome', ['priceGel'])->call('portalAccept', 'myhome');

        $row->refresh();
        $this->assertNull($row->action);
        $this->assertSame(100000.0, (float) $row->payload['priceGel']);
        Queue::assertNothingPushed();
    }

    public function test_photo_count_has_no_accept_checkbox(): void
    {
        $this->row(Portal::MyHome, PublicationStatus::Published, ['portal_state' => ['status' => 'active', 'fields' => ['priceGel' => 5.0], 'photoCount' => 3, 'number' => null, 'url' => null], 'diff' => [
            'priceGel' => ['ours' => 100000.0, 'portal' => 5.0], 'photoCount' => ['ours' => 2, 'portal' => 3],
        ]]);

        $this->page()->assertSeeHtml('value="priceGel"')->assertDontSeeHtml('value="photoCount"');
    }

    public function test_texts_exist_in_all_languages(): void
    {
        $load = fn (string $l): array => array_keys(Arr::dot((require base_path("lang/{$l}/gshome.php"))['portals']['card']));
        $ru = $load('ru');
        $this->assertNotEmpty($ru);
        $this->assertSame($ru, $load('en'));
        $this->assertSame($ru, $load('ka'));
    }

    public function test_renders_in_english_and_georgian(): void
    {
        $this->row(Portal::MyHome, PublicationStatus::Draft);

        app()->setLocale('en');
        $this->page()->assertSee('Publish')->assertSee('Delete draft');
        app()->setLocale('ka');
        $this->page()->assertSee('გამოქვეყნება')->assertSee('დრაფტის წაშლა');
    }

    // --- 01.12.2026: одно нажатие, коды отказов, «нет денег» ---

    public function test_without_live_row_publish_is_primary_and_save_draft_is_secondary(): void
    {
        $this->account($this->nino, Portal::MyHome); // у ss.ge черновика нет (решение 17.12)

        $this->page()
            ->assertSeeHtml("mountAction('portalPublishNew', { portal: 'myhome' })")
            ->assertSeeHtml("mountAction('portalSaveDraft', { portal: 'myhome' })")
            ->assertSeeTextInOrder(['MyHome', 'Опубликовать', 'Сохранить в черновик']);
    }

    public function test_one_press_publish_without_row_queues_publish_with_form_values_and_no_draft(): void
    {
        $this->account($this->nino, Portal::SsGe);

        $this->page()->callAction($this->portalArgs('portalPublishNew', 'ssge'), [
            'priceGel' => 2400, 'priceUsd' => 900, 'currency' => 'USD', 'description' => 'Одно нажатие',
            'photos' => [['url' => 'https://re.test/storage/1.webp']],
            'district' => 'ვაკე-საბურთალო', 'street' => 'ул. Чавчавадзе', 'streetNumber' => '10',
            'lat' => 41.71, 'lng' => 44.77,
        ])->assertHasNoActionErrors();

        $row = PortalPublication::query()->sole();
        $this->assertSame(PortalAction::PUBLISH, $row->action);
        $this->assertNull($row->draft_id);
        $this->assertSame(PublicationStatus::Queued, $row->status);
        $this->assertSame([2400, 'USD', 'Одно нажатие'], [(int) $row->payload['priceGel'], $row->payload['currency'], $row->payload['description']]);
        Queue::assertPushed(PortalAction::class, fn (PortalAction $j): bool => $j->action === PortalAction::PUBLISH && $j->publicationId === $row->id);
    }

    public function test_one_press_publish_reuses_a_removed_row(): void
    {
        $row = $this->row(Portal::SsGe, PublicationStatus::Removed);

        $this->page()->callAction($this->portalArgs('portalPublishNew', 'ssge'), [
            'priceGel' => 100, 'priceUsd' => 40, 'currency' => 'GEL', 'description' => 'x', 'photos' => [['url' => 'https://p.test/a.jpg']],
            'district' => 'Vake', 'street' => 'Chavchavadze', 'streetNumber' => '5', 'lat' => 41.7, 'lng' => 44.8,
        ])->assertHasNoActionErrors();

        $this->assertSame(1, PortalPublication::query()->count());
        $this->assertSame([PortalAction::PUBLISH, PublicationStatus::Queued], [$row->refresh()->action, $row->status]);
    }

    public function test_one_press_publish_with_missing_fields_on_unrefreshable_card_is_refused_and_creates_nothing(): void
    {
        $this->account($this->nino, Portal::MyHome); // карточка без состояния, актуализировать нельзя

        $this->page()->callAction($this->portalArgs('portalPublishNew', 'myhome'), [
            'priceGel' => 100, 'priceUsd' => 40, 'currency' => 'GEL', 'description' => 'x', 'photos' => [],
            'district' => 'ვაკე-საბურთალო', 'street' => 'ул. Чавчавадзе', 'streetNumber' => '10',
            'lat' => 41.71, 'lng' => 44.77, 'defaultExtras' => false,
        ])->assertNotified(__('gshome.portals.errors.missing_fields', ['portal' => 'MyHome', 'fields' => __('gshome.portals.errors.field.condition')]));

        $this->assertSame(0, PortalPublication::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_publish_form_prefills_address_and_keeps_district_edit(): void
    {
        RealEstateFake::fake(cards: [13 => RealEstateFake::listing([
            'address' => 'Бочоришвили 12',
            'building_status_slug' => 'new_building',
            'district' => ['id' => 2, 'title' => 'Глдани'],
        ])]);
        $this->account($this->nino, Portal::MyHome);

        $this->page()
            ->mountAction('portalPublishNew', ['portal' => 'myhome'])
            ->assertActionDataSet(fn (array $state): bool => $state['street'] === 'Бочоришвили'
                && $state['streetNumber'] === '12'
                && $state['district'] === 'Глдани' // своё значение из объявления — как есть
                && (float) $state['lat'] === 41.71
                && (float) $state['lng'] === 44.77)
            ->setActionData([
                'district' => 'საბურთალო', // значение — грузинское название, подпись — на языке агента
                'street' => 'Бочоришвили',
                'streetNumber' => '12',
                'lat' => 41.71,
                'lng' => 44.77,
                'priceGel' => 100, 'priceUsd' => 40, 'currency' => 'GEL', 'description' => 'x',
                'photos' => [['url' => 'https://re.test/storage/1.webp']],
                'condition' => 'white_frame',
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $payload = PortalPublication::query()->sole()->payload;
        $this->assertSame('საბურთალო', $payload['district']);
        $this->assertSame('Бочоришвили', $payload['street']);
        $this->assertSame('12', $payload['streetNumber']);
    }

    public function test_empty_district_is_rejected(): void
    {
        $this->account($this->nino, Portal::MyHome);

        $this->page()->callAction($this->portalArgs('portalPublishNew', 'myhome'), [
            'priceGel' => 100, 'priceUsd' => 40, 'currency' => 'GEL', 'description' => 'x',
            'photos' => [['url' => 'https://re.test/storage/1.webp']],
            'district' => null, 'street' => 'x', 'streetNumber' => '1', 'lat' => 41.7, 'lng' => 44.8,
            'condition' => 'white_frame',
        ])->assertHasActionErrors(['district']);
    }

    public function test_fill_and_publish_updates_missing_fields_on_the_same_draft_row(): void
    {
        $row = $this->row(Portal::MyHome, PublicationStatus::Draft, [
            'error' => 'нет полей',
            'error_code' => ['key' => 'gshome.portals.errors.missing_after_refresh', 'params' => ['portal' => 'MyHome', 'fields' => ['condition', 'coordinates']]],
            'payload' => (new ListingDraft(
                'sale', 'apartment', 'tbilisi', 'Vake', '12', 'Chavchavadze', '5', null, null, 80.0, 3, 2, 4, 9, null, 'new_building',
                100000.0, 37000.0, 'USD', 'Nice flat', ['https://p.test/a.jpg'], [], 'Agent Nino', '555000111',
            ))->toArray(),
        ]);

        $this->page()
            ->assertSee(__('gshome.portals.card.button.fill_and_publish'))
            // «Опубликовать» остаётся: на актуализируемой карточке оно само запускает сбор полной информации.
            ->assertSeeHtml("mountAction('portalPublish', { portal: 'myhome' })")
            ->callAction($this->portalArgs('portalFillAndPublish', 'myhome'), [
                'lat' => 41.71, 'lng' => 44.77, 'condition' => 'white_frame', 'defaultExtras' => false,
            ])
            ->assertHasNoActionErrors();

        $row->refresh();
        $this->assertSame(41.71, (float) $row->payload['lat']);
        $this->assertSame(44.77, (float) $row->payload['lng']);
        $this->assertSame('white_frame', $row->payload['condition']);
        $this->assertSame(PortalAction::PUBLISH, $row->action);
        Queue::assertPushed(PortalAction::class, fn (PortalAction $j): bool => $j->publicationId === $row->id);
    }

    public function test_draft_without_portal_fields_keeps_publish_that_starts_the_collect(): void
    {
        // Спека 09.12, раздел 2: сбор полной информации остаётся первым шагом. Черновик с неполной карточки
        // (нет точки и ремонта) по-прежнему публикуется одной кнопкой; ручной ввод — рядом, не вместо.
        // Http::fake копит заглушки, и отвечает первая: новый набор ответов — с чистого клиента.
        $this->app->instance(Factory::class, new Factory);
        Http::clearResolvedInstances();
        RealEstateFake::fake(
            cards: [13 => RealEstateFake::listing(['refreshable' => true, 'partial' => true])],
            refreshPosts: [Http::response(['data' => RealEstateFake::refresh()], 202)],
        );
        $row = $this->row(Portal::MyHome, PublicationStatus::Draft, [
            'payload' => (new ListingDraft(
                'sale', 'apartment', 'tbilisi', 'Vake', '12', 'Chavchavadze', '5', null, null, 80.0, 3, 2, 4, 9, null, 'new_building',
                100000.0, 37000.0, 'USD', 'Nice flat', ['https://p.test/a.jpg'], [], 'Agent Nino', '555000111',
            ))->toArray(),
        ]);

        $this->page()
            ->assertSeeHtml("mountAction('portalPublish', { portal: 'myhome' })")
            ->assertSeeHtml("mountAction('portalFillAndPublish', { portal: 'myhome' })")
            ->callAction($this->portalArgs('portalPublish', 'myhome'), ['defaultExtras' => false])
            ->assertHasNoActionErrors();

        $this->assertSame(PortalAction::COLLECT, $row->refresh()->action);
        Queue::assertPushed(PublishAfterRefresh::class, fn (PublishAfterRefresh $j): bool => $j->publicationId === $row->id);
    }

    public function test_fill_and_publish_does_not_accept_a_condition_the_portal_cannot_map(): void
    {
        // Ревью #27: состояние без кода MyHome проходило форму, а публикация снова говорила «нет состояния».
        $this->row(Portal::MyHome, PublicationStatus::Draft, [
            'error_code' => ['key' => 'gshome.portals.errors.missing_after_refresh', 'params' => ['portal' => 'MyHome', 'fields' => ['condition']]],
            'payload' => (new ListingDraft(
                'sale', 'apartment', 'tbilisi', 'Vake', '12', 'Chavchavadze', '5', 41.7, 44.8, 80.0, 3, 2, 4, 9, null, 'new_building',
                100000.0, 37000.0, 'USD', 'Nice flat', ['https://p.test/a.jpg'], [], 'Agent Nino', '555000111',
            ))->toArray(),
        ]);

        $this->page()
            ->callAction($this->portalArgs('portalFillAndPublish', 'myhome'), ['condition' => 'under_review', 'defaultExtras' => false])
            ->assertHasActionErrors(['condition']);
    }

    public function test_full_window_keeps_a_condition_the_portal_cannot_map_when_untouched(): void
    {
        // Повторное ревью #27: Select отверг бы непереданное агентом значение, и окно не сохранялось бы.
        $draft = (new ListingDraft(
            'sale', 'apartment', 'tbilisi', 'Vake', '12', 'Chavchavadze', '5', 41.7, 44.8, 80.0, 3, 2, 4, 9, 'under_review', null,
            100000.0, 37000.0, 'USD', 'Nice flat', ['https://p.test/a.jpg'], [], 'Agent Nino', '555000111',
        ))->toArray();
        $row = $this->row(Portal::MyHome, PublicationStatus::Draft, ['payload' => $draft]);

        $this->page()->callAction($this->portalArgs('portalEdit', 'myhome'), ['priceUsd' => 38000])
            ->assertHasNoActionErrors();

        $this->assertSame('under_review', $row->refresh()->payload['condition']);
    }

    public function test_owner_phone_typed_into_the_street_is_scrubbed(): void
    {
        $this->row(Portal::MyHome, PublicationStatus::Failed);

        $this->page()->callAction($this->portalArgs('portalSaveDraft', 'myhome'), ['street' => 'Чавчавадзе 555123456', 'streetNumber' => '555123456'])
            ->assertHasNoActionErrors();

        $payload = PortalPublication::query()->sole()->payload;
        $this->assertStringNotContainsString('555123456', (string) $payload['street']);
        $this->assertStringNotContainsString('555123456', (string) $payload['streetNumber']);
    }

    public function test_fill_and_publish_does_not_touch_a_row_that_became_published(): void
    {
        $row = $this->row(Portal::MyHome, PublicationStatus::Published);
        $before = $row->fresh()->payload;

        $this->page()->callAction($this->portalArgs('portalFillAndPublish', 'myhome'));

        $row->refresh();
        $this->assertSame($before, $row->payload);
        $this->assertNull($row->ours_changed_at);
    }

    public function test_save_draft_without_district_choices_is_not_blocked(): void
    {
        // Ревью #27: у объявления нет города — выбрать район не из чего, окно всё равно сохраняется.
        $this->app->instance(Factory::class, new Factory);
        Http::clearResolvedInstances();
        RealEstateFake::configure();
        RealEstateFake::fake(cards: [13 => RealEstateFake::listing(['city' => null, 'district' => null])]);
        $this->account($this->nino, Portal::MyHome);

        $this->page()->callAction($this->portalArgs('portalSaveDraft', 'myhome'), ['district' => null])
            ->assertHasNoActionErrors();

        $this->assertNull(PortalPublication::query()->sole()->payload['district']);
    }

    public function test_coordinates_out_of_range_are_rejected(): void
    {
        $this->account($this->nino, Portal::MyHome);

        $this->page()->callAction($this->portalArgs('portalSaveDraft', 'myhome'), ['lat' => 4171, 'lng' => 44.77])
            ->assertHasActionErrors(['lat']);
    }

    public function test_queued_row_without_portal_fields_offers_no_fill_and_publish(): void
    {
        // «Изменить нашу копию» у queued нет (черновик ещё не сохранён): окно ручного ввода там упало бы.
        $this->row(Portal::MyHome, PublicationStatus::Queued, [
            'payload' => (new ListingDraft(
                'sale', 'apartment', 'tbilisi', 'Vake', '12', 'Chavchavadze', '5', null, null, 80.0, 3, 2, 4, 9, null, 'new_building',
                100000.0, 37000.0, 'USD', 'Nice flat', ['https://p.test/a.jpg'], [], 'Agent Nino', '555000111',
            ))->toArray(),
        ]);

        $this->page()
            ->assertSeeHtml("mountAction('portalPublish', { portal: 'myhome' })")
            ->assertDontSeeHtml("mountAction('portalFillAndPublish', { portal: 'myhome' })");
    }

    public function test_myhome_form_hints_to_save_draft_when_photos_exceed_ten(): void
    {
        $urls = array_map(fn (int $i): string => "https://p.test/{$i}.jpg", range(1, 11));
        $row = $this->row(Portal::MyHome, PublicationStatus::Draft);
        $row->update(['payload' => array_replace($row->payload, ['photoUrls' => $urls])]);

        $page = $this->page()
            ->mountAction('portalSaveDraft', ['portal' => 'myhome'])
            ->assertActionDataSet(fn (array $state): bool => count($state['photos'] ?? []) === 11);
        $view = $page->instance();
        $this->assertInstanceOf(ListingView::class, $view);
        $photos = $view->getSchema((string) $view->getMountedActionSchemaName())->getComponent('photos');
        $this->assertNotNull($photos);
        $below = $photos->getChildSchema('below_content');
        $this->assertNotNull($below);
        $texts = collect($below->getComponents())->map(fn (mixed $c): string => $c instanceof Text
            ? (string) $c->getContent()
            : '')->filter()->all();
        $this->assertContains(__('gshome.portals.card.form.photos_myhome_hint'), $texts);
    }

    public function test_steps_show_progress_and_the_failed_step(): void
    {
        $row = $this->row(Portal::MyHome, PublicationStatus::Queued, ['action' => PortalAction::PUBLISH, 'stage' => 'create']);
        $this->page()
            ->assertSeeHtml('data-step="info:done"')
            ->assertSeeHtml('data-step="photos:done"')
            ->assertSeeHtml('data-step="create:current"')
            ->assertSeeHtml('data-step="pay:todo"');

        $row->forceFill(['action' => null, 'status' => PublicationStatus::Failed, 'error' => 'boom'])->save();
        $this->page()->assertSeeHtml('data-step="create:failed"')->assertSee('boom');

        $row->forceFill(['status' => PublicationStatus::Published, 'external_id' => 'EXT1', 'error' => null])->save();
        $this->page()->assertDontSeeHtml('data-portal-steps');
    }

    public function test_ssge_collect_steps_have_no_payment(): void
    {
        $this->row(Portal::SsGe, PublicationStatus::Queued, ['action' => PortalAction::COLLECT, 'stage' => 'collect']);

        $this->page()->assertSeeHtml('data-step="info:current"')->assertDontSeeHtml('data-step="pay:');
    }

    public function test_collecting_row_shows_the_waiting_text(): void
    {
        $this->row(Portal::MyHome, PublicationStatus::Draft, ['action' => PortalAction::COLLECT]);

        $this->page()->assertSee('собираем полную информацию с сайта…')->assertSee(__('gshome.portals.card.collecting'))
            ->assertDontSeeHtml("mountAction('portalPublish', { portal: 'myhome' })");
    }

    public function test_known_refusal_is_shown_in_the_viewers_language(): void
    {
        $this->row(Portal::SsGe, PublicationStatus::Draft, ['error' => 'по-русски', 'error_code' => ['key' => 'gshome.portals.errors.ssge_limit', 'params' => []]]);
        $this->row(Portal::MyHome, PublicationStatus::Failed, ['error' => 'MyHome отклонил данные — price: bad']);

        app()->setLocale('en');
        $this->page()
            ->assertSee(__('gshome.portals.errors.ssge_limit', [], 'en'))
            ->assertDontSee('по-русски')
            ->assertSee('MyHome отклонил данные — price: bad'); // свободный текст портала — как есть
    }

    public function test_new_error_text_without_code_clears_the_old_code(): void
    {
        $row = $this->row(Portal::SsGe, PublicationStatus::Draft, ['error' => 'x', 'error_code' => ['key' => 'gshome.portals.errors.ssge_limit', 'params' => []]]);

        $row->forceFill(['error' => 'Другая ошибка'])->save();
        $this->assertNull($row->refresh()->error_code);

        $row->forceFill(['error' => 'y', 'error_code' => ['key' => 'gshome.portals.errors.ssge_limit', 'params' => []]])->save();
        $row->forceFill(['error' => null])->save();
        $this->assertNull($row->refresh()->error_code);
    }

    public function test_no_money_modal_opens_once_when_polling_picks_up_the_ssge_limit(): void
    {
        $row = $this->row(Portal::SsGe, PublicationStatus::Draft, ['action' => PortalAction::PUBLISH]);
        $page = $this->page();

        $page->call('portalPoll')->assertActionNotMounted('portalNoMoney');

        $row->forceFill(['action' => null, 'error' => 'лимит', 'error_code' => ['key' => 'gshome.portals.errors.ssge_limit_reason', 'params' => ['reason' => 'Balance not enough']]])->save();
        $page->call('portalPoll')->assertActionMounted('portalNoMoney');
        $action = $this->mountedAction($page);
        $this->assertSame(__('gshome.portals.card.money.title', ['portal' => 'ss.ge']), $action->getModalHeading());
        $this->assertSame(__('gshome.portals.card.money.limit', ['portal' => 'ss.ge']), $action->getModalDescription());
        $this->assertSame(Portal::SsGe->cabinetUrl(), $action->getExtraModalFooterActions()['portalCabinet']->getUrl());

        $page->call('unmountAction')->call('portalPoll')->assertActionNotMounted('portalNoMoney');
    }

    public function test_no_money_modal_for_myhome_unpaid_publication(): void
    {
        $row = $this->row(Portal::MyHome, PublicationStatus::Draft, ['action' => PortalAction::PUBLISH]);
        $page = $this->page();

        $row->forceFill(['action' => null, 'status' => PublicationStatus::Published, 'draft_id' => null, 'external_id' => 'EXT1',
            'portal_state' => ['status' => 'unpaid', 'fields' => [], 'photoCount' => 2, 'number' => '1', 'url' => null]])->save();
        $page->call('portalPoll')->assertActionMounted('portalNoMoney');
        $this->assertStringContainsString('«Оплатить»', (string) $this->mountedAction($page)->getModalDescription());
        $this->assertSame(Portal::MyHome->cabinetUrl(), $this->mountedAction($page)->getExtraModalFooterActions()['portalCabinet']->getUrl());
    }

    public function test_no_money_modal_opens_again_after_a_new_publish_press_even_without_a_busy_poll(): void
    {
        // Отказ уже был показан; агент пополнил счёт, нажал «Опубликовать», а ss.ge снова отказал быстрее опроса.
        $limit = ['key' => 'gshome.portals.errors.ssge_limit', 'params' => []];
        $row = $this->row(Portal::SsGe, PublicationStatus::Draft, ['error' => 'лимит', 'error_code' => $limit]);
        $this->account($this->nino, Portal::SsGe);
        $page = $this->page();
        $page->call('portalPoll')->assertActionNotMounted('portalNoMoney');

        $page->callAction($this->portalArgs('portalPublish', 'ssge'));
        $this->assertSame(PortalAction::PUBLISH, $row->refresh()->action);
        $row->forceFill(['action' => null, 'error' => 'лимит', 'error_code' => $limit])->save();

        $page->call('portalPoll')->assertActionMounted('portalNoMoney');
    }

    public function test_pin_closed_while_collecting_refuses_the_publish(): void
    {
        $row = $this->row(Portal::MyHome, PublicationStatus::Draft, ['action' => PortalAction::COLLECT]);
        // Снять с себя при сборе нельзя (решение 21.12), но пин закрывают и передача, «недоступен», закрытие объекта.
        $this->pin->update(['status' => ListingPin::CLOSED, 'closed_reason' => 'unavailable', 'closed_at' => now()]);

        $published = app(Publications::class)->collected($row, Listing::fromApi(RealEstateFake::listing(['condition_slug' => 'white_frame']), 'ru'), $this->nino);

        $this->assertFalse($published);
        $this->assertNull($row->refresh()->action);
        $this->assertSame('gshome.portals.action.not_allowed', $row->error_code['key'] ?? null);
        Queue::assertNotPushed(PortalAction::class);
    }

    public function test_no_money_modal_waits_while_another_action_is_open(): void
    {
        $row = $this->row(Portal::SsGe, PublicationStatus::Draft, ['action' => PortalAction::PUBLISH]);
        $page = $this->page()->mountAction('portalEdit', ['portal' => 'ssge']);

        $row->forceFill(['action' => null, 'error' => 'лимит', 'error_code' => ['key' => 'gshome.portals.errors.ssge_limit', 'params' => []]])->save();
        $page->call('portalPoll')->assertActionMounted('portalEdit')->assertActionNotMounted('portalNoMoney');
        $this->assertSame([], $page->get('portalMoneySeen')); // не отмечено: покажем позже

        $page->call('unmountAction')->call('portalPoll')->assertActionMounted('portalNoMoney');
    }

    public function test_stale_collect_row_is_not_shown_as_collecting(): void
    {
        $row = $this->row(Portal::MyHome, PublicationStatus::Draft, ['action' => PortalAction::COLLECT]);
        PortalPublication::query()->whereKey($row->id)->update(['updated_at' => now()->subSeconds(PortalPublication::STALE_COLLECT_SECONDS + 1)]);

        $this->page()->assertDontSee(__('gshome.portals.card.collecting'))->assertDontSeeHtml('wire:poll.5s')
            ->assertSeeHtml("mountAction('portalPublish', { portal: 'myhome' })");
    }

    public function test_no_money_result_from_before_the_page_opened_does_not_pop_up(): void
    {
        $this->row(Portal::SsGe, PublicationStatus::Draft, ['error' => 'лимит', 'error_code' => ['key' => 'gshome.portals.errors.ssge_limit', 'params' => []]]);

        $page = $this->page()->call('portalPoll')->assertActionNotMounted('portalNoMoney');
        $this->assertSame([PortalPublication::query()->sole()->id => 'limit'], $page->get('portalMoneySeen'));
    }

    public function test_ssge_card_hides_save_draft_and_shows_collector_hint(): void
    {
        $this->account($this->nino, Portal::SsGe);
        $this->account($this->nino, Portal::MyHome);
        Cache::put('collector-binding:'.$this->nino->id, new BindingStatus(false), 60);

        $this->page()
            ->assertSeeHtml("mountAction('portalSaveDraft', { portal: 'myhome' })")
            ->assertDontSeeHtml("mountAction('portalSaveDraft', { portal: 'ssge' })")
            ->assertSeeHtml("mountAction('portalPublishNew', { portal: 'ssge' })") // статус мог устареть: публиковать можно
            ->assertSee(__('gshome.portals.card.collector.not_bound'));
    }

    public function test_ssge_card_says_collector_is_offline(): void
    {
        $this->account($this->nino, Portal::SsGe);
        Cache::put('collector-binding:'.$this->nino->id, new BindingStatus(true, 'Mac', false, '1.3.0', true), 60);

        $this->page()->assertSee(__('gshome.portals.card.collector.offline'));
    }

    public function test_ssge_card_has_no_hint_when_collector_is_ready(): void
    {
        $this->account($this->nino, Portal::SsGe);
        Cache::put('collector-binding:'.$this->nino->id, new BindingStatus(true, 'Mac', true, '1.3.0', true), 60);

        $this->page()
            ->assertDontSee(__('gshome.portals.card.collector.offline'))
            ->assertDontSee(__('gshome.portals.card.collector.not_bound'))
            ->assertDontSee(__('gshome.portals.card.collector.too_old'));
    }

    public function test_ssge_hint_is_about_the_row_owners_app_not_the_viewers(): void
    {
        $this->row(Portal::SsGe, PublicationStatus::Draft);
        Cache::put('collector-binding:'.$this->nino->id, new BindingStatus(true, 'Mac', false, '1.3.0', true), 60); // у агента — не в сети
        Cache::put('collector-binding:'.$this->lead->id, new BindingStatus(false), 60); // у тимлида — не привязана

        $this->page($this->lead)
            ->assertSee(__('gshome.portals.card.collector.offline'))
            ->assertDontSee(__('gshome.portals.card.collector.not_bound'));
    }

    public function test_unpaid_myhome_listing_shows_pay_and_queues_the_payment(): void
    {
        $row = $this->row(Portal::MyHome, PublicationStatus::Published, ['portal_state' => ['status' => 'unpaid']]);

        $this->page()->assertSeeHtml("mountAction('portalPay', { portal: 'myhome' })")
            ->callAction($this->portalArgs('portalPay', 'myhome'));

        $this->assertSame(PortalAction::PAY, $row->refresh()->action);
    }

    public function test_paid_myhome_listing_has_no_pay_button(): void
    {
        $this->row(Portal::MyHome, PublicationStatus::Published, ['portal_state' => ['status' => 'active']]);

        $this->page()->assertDontSeeHtml("mountAction('portalPay'");
    }

    /** @param  array<string, mixed>  $o */
    private function fakeCard(array $o): void
    {
        $this->app->instance(Factory::class, new Factory);
        Http::clearResolvedInstances();
        RealEstateFake::fake(cards: $o === [] ? [] : [13 => RealEstateFake::listing($o)]);
        RealEstateFake::seedPortalCodes();
    }

    public function test_publish_buttons_go_away_when_the_collect_found_the_listing_removed(): void
    {
        $this->account($this->nino, Portal::MyHome);
        $page = $this->page()->assertSeeHtml("mountAction('portalPublishNew', { portal: 'myhome' })");

        // Сбор вело задание из очереди: признака refresh.removed у страницы нет, карточка в API уже 404.
        $this->row(Portal::SsGe, PublicationStatus::Failed, [
            'error' => 'x', 'error_code' => ['key' => 'gshome.portals.errors.listing_removed', 'params' => ['site' => 'ss.ge', 'time' => '21.12.2026 19:55']],
        ]);
        $this->fakeCard([]);

        $page->call('portalPoll')
            ->assertSee(__('gshome.portals.card.listing_removed'))
            ->assertDontSeeHtml("mountAction('portalPublishNew'")
            ->callAction($this->portalArgs('portalPublishNew', 'myhome'));
        $this->assertSame(1, PortalPublication::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_old_removed_error_does_not_lock_a_listing_that_is_back(): void
    {
        $this->row(Portal::SsGe, PublicationStatus::Failed, [
            'error' => 'x', 'error_code' => ['key' => 'gshome.portals.errors.listing_removed', 'params' => ['site' => 'ss.ge', 'time' => '21.12.2026 19:55']],
        ]);

        $this->page()
            ->assertDontSee(__('gshome.portals.card.listing_removed'))
            ->assertSeeHtml("mountAction('portalPublishNew', { portal: 'ssge' })");
    }

    public function test_land_and_unready_commercial_show_why_instead_of_a_button(): void
    {
        $this->account($this->nino, Portal::MyHome);
        $this->fakeCard(['property_type' => ['id' => 4, 'slug' => 'land', 'title' => 'Участок']]);
        $this->page()
            ->assertSee(__('gshome.portals.errors.land_in_cabinet', ['portal' => 'MyHome']))
            ->assertDontSeeHtml("mountAction('portalPublishNew', { portal: 'myhome' })");

        $this->fakeCard(['property_type' => ['id' => 5, 'slug' => 'commercial', 'title' => 'Коммерция']]);
        RealEstateFake::seedPortalCodesWithoutCommercial();
        $this->page()->assertSee(__('gshome.portals.errors.commercial_not_ready', ['portal' => 'MyHome']))
            ->assertDontSeeHtml("mountAction('portalPublishNew', { portal: 'myhome' })");
    }

    public function test_commercial_window_asks_for_the_kind_and_building_status_ssge_knows(): void
    {
        $this->account($this->nino, Portal::SsGe);
        $this->fakeCard([
            'property_type' => ['id' => 5, 'slug' => 'commercial', 'title' => 'Коммерция'],
            'commercial_type_slug' => 'car_wash', 'building_status_slug' => null, 'condition_slug' => 'white_frame',
        ]);
        $form = [
            'priceGel' => 100, 'priceUsd' => 40, 'currency' => 'GEL', 'description' => 'x', 'photos' => [['url' => 'https://re.test/storage/1.webp']],
            'district' => 'Vake', 'street' => 'x', 'streetNumber' => '1', 'lat' => 41.7, 'lng' => 44.8, 'defaultExtras' => false,
        ];

        // Автомойки у ss.ge нет, статуса здания нет ни на одном сайте: сбор их не даст — просим сразу.
        $this->page()->callAction($this->portalArgs('portalPublishNew', 'ssge'), $form + ['commercialType' => 'car_wash', 'buildingStatus' => null])
            ->assertHasActionErrors(['commercialType', 'buildingStatus']);

        $this->page()->callAction($this->portalArgs('portalPublishNew', 'ssge'), $form + ['commercialType' => 'trade', 'buildingStatus' => 'old_building'])
            ->assertHasNoActionErrors();
        $row = PortalPublication::query()->sole();
        $this->assertSame(['trade', 'old_building', PortalAction::PUBLISH], [$row->payload['commercialType'], $row->payload['buildingStatus'], $row->action]);
        $this->assertSame([], array_diff(['commercialType', 'buildingStatus'], $row->payload['agentEdited']), json_encode($row->payload['agentEdited']));
    }

    public function test_fill_and_publish_offers_missing_building_status(): void
    {
        $row = $this->row(Portal::MyHome, PublicationStatus::Draft);

        $this->page()->callAction($this->portalArgs('portalFillAndPublish', 'myhome'), ['buildingStatus' => 'new_building', 'defaultExtras' => false])
            ->assertHasNoActionErrors();

        $this->assertSame(['new_building', PortalAction::PUBLISH], [$row->refresh()->payload['buildingStatus'], $row->action]);
    }

    public function test_publish_window_ticks_default_extras_and_keeps_an_unticked_choice(): void
    {
        $row = $this->row(Portal::MyHome, PublicationStatus::Draft);

        $this->page()->mountAction('portalPublish', ['portal' => 'myhome'])
            ->assertActionDataSet(fn (array $state): bool => $state['defaultExtras'] === true)
            ->callMountedAction()->assertHasNoActionErrors();
        // Статуса здания в копии нет, но набор его даёт: публикация идёт сразу. Сами данные копии не меняются.
        $this->assertSame([true, 'white_frame', null, PortalAction::PUBLISH], [
            $row->refresh()->payload['defaultExtras'], $row->payload['condition'], $row->payload['buildingStatus'], $row->action,
        ]);

        $row->forceFill(['action' => null, 'payload' => ['defaultExtras' => false] + $row->payload])->save();
        $this->page()->mountAction('portalEdit', ['portal' => 'myhome'])
            ->assertActionDataSet(fn (array $state): bool => $state['defaultExtras'] === false);
    }

    public function test_edit_of_a_listing_published_before_the_checkbox_leaves_it_off(): void
    {
        $this->row(Portal::MyHome, PublicationStatus::Published);

        $this->page()->mountAction('portalEdit', ['portal' => 'myhome'])
            ->assertActionDataSet(fn (array $state): bool => $state['defaultExtras'] === false);
    }

    private function clearCooperation(): void
    {
        $this->pin->update(['agreed_at' => null, 'agreed_by' => null, 'agreed_price' => null, 'agreed_currency' => null, 'commission_kind' => null, 'commission_percent' => null]);
    }

    public function test_publish_requires_cooperation_and_saves_it_for_the_register(): void
    {
        $this->clearCooperation();
        $this->pin->update(['owner_price' => 95000, 'owner_currency' => 'USD', 'register_address' => 'Адрес агента']);
        $this->account($this->nino, Portal::SsGe);
        $form = ['priceUsd' => 37000, 'currency' => 'USD', 'district' => 'ვაკე-საბურთალო', 'street' => 'ул. Чавчавадзе', 'streetNumber' => '10', 'lat' => 41.71, 'lng' => 44.77];

        $this->page()->callAction($this->portalArgs('portalPublishNew', 'ssge'), $form)
            ->assertHasActionErrors(['agreed_price', 'commission_kind']);
        $this->assertSame(0, PortalPublication::query()->count());

        $this->page()->callAction($this->portalArgs('portalPublishNew', 'ssge'), $form + [
            'agreed_price' => 90000, 'agreed_currency' => 'USD', 'commission_kind' => 'fixed', 'commission_amount' => 1500,
        ])->assertHasNoActionErrors();

        $pin = $this->pin->refresh();
        $this->assertSame('fixed', $pin->commission_kind?->value);
        $this->assertSame('1500.00', $pin->commission_amount);
        $this->assertSame('95000.00', $pin->owner_price);
        $this->assertSame('Адрес агента', $pin->register_address);
        $this->assertSame(1, PortalPublication::query()->count());
    }

    public function test_publishing_a_draft_requires_cooperation_too(): void
    {
        $this->clearCooperation();
        $this->row(Portal::MyHome, PublicationStatus::Draft);

        $this->page()->callAction($this->portalArgs('portalPublish', 'myhome'))
            ->assertHasActionErrors(['agreed_price', 'commission_kind']);
        Queue::assertNothingPushed();
    }

    public function test_one_button_publishes_on_both_portals(): void
    {
        $this->account($this->nino, Portal::MyHome);
        $this->account($this->nino, Portal::SsGe);

        $this->page()->assertSeeHtml("mountAction('portalPublishBoth')")
            ->callAction('portalPublishBoth', ['priceUsd' => 37000, 'currency' => 'USD', 'district' => 'ვაკე-საბურთალო', 'street' => 'ул. Чавчавадзе', 'streetNumber' => '10', 'lat' => 41.71, 'lng' => 44.77, 'condition' => 'newly_renovated'])
            ->assertHasNoActionErrors();

        $rows = PortalPublication::query()->get()->keyBy(fn (PortalPublication $r): string => $r->portal->value);
        $this->assertEqualsCanonicalizing(['myhome', 'ssge'], $rows->keys()->all());
        foreach ($rows as $row) {
            $this->assertEquals(37000, $row->payload['priceUsd']);
            $this->assertNotNull($row->action);
        }
    }

    public function test_refusal_of_one_portal_does_not_stop_the_other(): void
    {
        $this->account($this->nino, Portal::MyHome);
        $this->account($this->nino, Portal::SsGe);
        $page = $this->page()->mountAction('portalPublishBoth');
        // Пока окно было открыто, вход MyHome перестал работать.
        PortalAccount::query()->where('portal', Portal::MyHome->value)->update(['status' => PortalAccountStatus::AuthFailed->value]);

        $page->setActionData(['priceUsd' => 37000, 'currency' => 'USD', 'district' => 'ვაკე-საბურთალო', 'street' => 'ул. Чавчавадзе', 'streetNumber' => '10', 'lat' => 41.71, 'lng' => 44.77, 'condition' => 'newly_renovated'])->callMountedAction();

        $this->assertSame([Portal::SsGe], PortalPublication::query()->get()->pluck('portal')->all());
    }

    public function test_both_button_needs_both_portals_free(): void
    {
        $this->account($this->nino, Portal::SsGe);
        $this->page()->assertDontSeeHtml("mountAction('portalPublishBoth')");
        $this->row(Portal::MyHome, PublicationStatus::Published);
        $this->page()->assertDontSeeHtml("mountAction('portalPublishBoth')");
    }

    public function test_published_number_can_be_copied(): void
    {
        $this->row(Portal::MyHome, PublicationStatus::Published, ['external_number' => '24681012', 'external_url' => 'https://www.myhome.ge/pr/24681012/']);

        $this->page()->assertSeeHtml('data-copy-portal-number="24681012"')
            ->assertSeeHtml('data-copy-portal-link="https://www.myhome.ge/pr/24681012/"');
    }

    public function test_agent_without_a_phone_sees_the_reason_instead_of_publish_buttons(): void
    {
        $this->account($this->nino, Portal::MyHome);
        $this->account($this->nino, Portal::SsGe);
        $this->page()
            ->assertDontSee(__('gshome.portals.start.no_phone'))
            ->assertSeeHtml("mountAction('portalPublishNew', { portal: 'myhome' })");

        $this->nino->phones()->delete();

        $this->page()
            ->assertSee(__('gshome.portals.start.no_phone'))
            ->assertDontSeeHtml("mountAction('portalPublishNew'")
            ->assertDontSeeHtml("mountAction('portalPublishBoth'")
            ->assertDontSeeHtml("mountAction('portalSaveDraft'");
    }
}
