<?php

namespace Tests\Feature\Filament;

use App\Crm\Exclusives;
use App\Crm\Pins;
use App\Enums\ClientTag;
use App\Enums\Direction;
use App\Filament\Pages\ListingView;
use App\Filament\Pages\MyObjects;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Clients\Pages\ListClients;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Models\Client;
use App\Models\ListingPin;
use App\Models\User;
use App\RealEstate\Listing;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Livewire\Livewire;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

/** Спека 2026-12-09-exclusive-rent: кнопки, фильтры и пункты меню. */
class ExclusivesUiTest extends TestCase
{
    use RefreshDatabase;

    private User $lead;

    private User $nino;

    protected function setUp(): void
    {
        parent::setUp();
        RealEstateFake::configure();
        $this->lead = User::factory()->teamLead(null, Direction::Rent)->create();
        $this->nino = User::factory()->agent($this->lead)->create(['name' => 'Нино']);
    }

    /** @return array<string, mixed> */
    private function card(int $id, string $deal = 'rent'): array
    {
        return RealEstateFake::listing([
            'id' => $id, 'title' => ['ru' => "Объект $id"],
            'deal_type' => ['id' => $deal === 'rent' ? 2 : 1, 'slug' => $deal, 'title' => $deal],
        ]);
    }

    private function take(int $id, User $by, string $deal = 'rent'): ListingPin
    {
        return app(Pins::class)->take(Listing::fromApi($this->card($id, $deal), 'ru'), $by);
    }

    public function test_rent_card_toggles_the_mark_and_a_second_agent_sees_it(): void
    {
        RealEstateFake::fake(cards: [31 => $this->card(31)]);
        $pin = $this->take(31, $this->nino);
        $this->actingAs($this->nino);

        Livewire::test(ListingView::class, ['listing' => 31])
            ->assertActionVisible('toggleExclusive')
            ->callAction('toggleExclusive')
            ->assertNotified(__('gshome.crm.exclusive.object_on'))
            ->assertSee(__('gshome.crm.exclusive.badge'));
        $this->assertNotNull($pin->object()->firstOrFail()->exclusive_at);

        $other = User::factory()->agent(User::factory()->teamLead(null, Direction::Rent)->create())->create();
        $this->take(31, $other);
        $this->actingAs($other);
        Livewire::test(ListingView::class, ['listing' => 31])->assertSee(__('gshome.crm.exclusive.badge'));
    }

    public function test_sale_card_has_no_exclusive_button(): void
    {
        $lead = User::factory()->teamLead()->create();
        $agent = User::factory()->agent($lead)->create();
        RealEstateFake::fake(cards: [32 => $this->card(32, 'sale')]);
        $this->take(32, $agent, 'sale');
        $this->actingAs($agent);

        Livewire::test(ListingView::class, ['listing' => 32])->assertActionHidden('toggleExclusive');
    }

    public function test_my_objects_filter_shows_only_marked_rent_objects_in_viewer_scope(): void
    {
        RealEstateFake::fake(cards: [33 => $this->card(33), 34 => $this->card(34), 35 => $this->card(35)]);
        $marked = $this->take(33, $this->nino);
        $this->take(34, $this->nino);
        app(Exclusives::class)->toggleObject($marked, $this->nino);
        // Чужой отмеченный объект вне прав агента.
        $stranger = User::factory()->agent(User::factory()->teamLead(null, Direction::Rent)->create())->create();
        app(Exclusives::class)->toggleObject($this->take(35, $stranger), $stranger);

        $this->actingAs($this->nino);
        Livewire::withQueryParams(['exclusive' => 1])->test(MyObjects::class)
            ->assertSet('exclusive', true)
            ->assertSee('Объект 33')
            ->assertDontSee('Объект 34')
            ->assertDontSee('Объект 35')
            ->set('exclusive', false)
            ->assertSee('Объект 34');
    }

    public function test_menu_has_one_exclusive_item_for_rent_but_not_for_sale(): void
    {
        $this->actingAs($this->nino);
        $labels = $this->navigationLabels();
        $this->assertSame(1, count(array_keys($labels, __('gshome.crm.exclusive.nav'), true)));
        $this->assertStringContainsString('filters', urldecode($this->navigationUrl(__('gshome.crm.exclusive.nav'))));

        $this->actingAs(User::factory()->agent(User::factory()->teamLead()->create())->create());
        $this->assertNotContains(__('gshome.crm.exclusive.nav'), $this->navigationLabels());
    }

    public function test_exclusive_item_is_active_on_both_tabs(): void
    {
        $this->actingAs($this->nino);
        foreach ([ClientResource::exclusiveUrl(), MyObjects::getUrl(['exclusive' => 1])] as $url) {
            $this->fakeRequest($url);
            $this->assertContains(__('gshome.crm.exclusive.nav'), $this->activeLabels(), $url);
            $this->assertNotContains(MyObjects::getNavigationLabel(), $this->activeLabels(), $url);
            $this->assertNotContains(ClientResource::getNavigationLabel(), $this->activeLabels(), $url);
        }
    }

    public function test_tabs_switch_between_clients_and_objects(): void
    {
        $this->actingAs($this->nino);

        Livewire::test(ListClients::class)
            ->assertDontSee(__('gshome.crm.exclusive.tab_objects'))
            ->filterTable('exclusive')
            ->assertSee(__('gshome.crm.exclusive.tab_objects'))
            ->assertSee(e(MyObjects::getUrl(['exclusive' => 1])), false);

        Livewire::withQueryParams(['exclusive' => 1])->test(MyObjects::class)
            ->assertSee(__('gshome.crm.exclusive.tab_clients'))
            ->assertSee(e(ClientResource::exclusiveUrl()), false);
    }

    public function test_rent_client_is_marked_from_the_card_and_found_by_the_filter(): void
    {
        $tenant = Client::factory()->create(['created_by' => $this->nino->id, 'tags' => [ClientTag::Tenant->value], 'first_name' => 'Арендатор']);
        $buyer = Client::factory()->create(['created_by' => $this->nino->id, 'tags' => [ClientTag::Buyer->value], 'first_name' => 'Покупатель']);
        $this->actingAs($this->nino);

        Livewire::test(ViewClient::class, ['record' => $buyer->getRouteKey()])->assertActionHidden('toggleExclusive');
        Livewire::test(ViewClient::class, ['record' => $tenant->getRouteKey()])
            ->assertActionVisible('toggleExclusive')
            ->callAction('toggleExclusive')
            ->assertNotified(__('gshome.crm.exclusive.client_on'));
        $this->assertNotNull($tenant->refresh()->exclusive_at);

        // Отметка у клиента, который потерял арендную пометку, в фильтре не всплывает.
        $former = Client::factory()->create(['tags' => [ClientTag::Buyer->value], 'exclusive_at' => now(), 'exclusive_by' => $this->nino->id]);

        Livewire::test(ListClients::class)
            ->filterTable('exclusive')
            ->assertCanSeeTableRecords([$tenant])
            ->assertCanNotSeeTableRecords([$buyer, $former]);
    }

    public function test_turned_off_filter_in_the_address_highlights_plain_clients(): void
    {
        // Повторное ревью #27: выключенный фильтр Livewire пишет в адрес строкой 'false', а (bool) 'false' — true.
        $this->actingAs($this->nino);
        $this->fakeRequest(ClientResource::getUrl('index', ['filters' => ['exclusive' => ['isActive' => 'false']]]));

        $this->assertNotContains(__('gshome.crm.exclusive.nav'), $this->activeLabels());
        $this->assertContains(ClientResource::getNavigationLabel(), $this->activeLabels());
    }

    private function fakeRequest(string $url): void
    {
        $request = Request::create($url);
        $request->setRouteResolver(fn () => app('router')->getRoutes()->match($request));
        $this->app->instance('originalRequest', $request);
    }

    /** @return list<string> */
    private function activeLabels(): array
    {
        return array_values(array_map(
            fn (NavigationItem $i): string => (string) $i->getLabel(),
            array_filter($this->navigationItems(), fn (NavigationItem $i): bool => $i->isActive()),
        ));
    }

    /** @return list<string> */
    private function navigationLabels(): array
    {
        return array_map(fn (NavigationItem $i): string => (string) $i->getLabel(), $this->navigationItems());
    }

    private function navigationUrl(string $label): string
    {
        foreach ($this->navigationItems() as $item) {
            if ($item->getLabel() === $label) {
                return (string) $item->getUrl();
            }
        }
        $this->fail("No navigation item $label");
    }

    /** @return list<NavigationItem> */
    private function navigationItems(): array
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        return array_values(array_filter(
            [...MyObjects::getNavigationItems(), ...ClientResource::getNavigationItems()],
            fn (NavigationItem $i): bool => $i->isVisible(),
        ));
    }
}
