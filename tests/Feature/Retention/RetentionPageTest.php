<?php

namespace Tests\Feature\Retention;

use App\Crm\Matching;
use App\Crm\Pins;
use App\Enums\ClientHousing;
use App\Enums\ClientTag;
use App\Enums\Direction;
use App\Filament\Pages\ListingView;
use App\Filament\Pages\MyObjects;
use App\Filament\Pages\RegisterPage;
use App\Filament\Pages\RetentionPage;
use App\Filament\Resources\Clients\ClientResource;
use App\Livewire\RetentionAnswer;
use App\Models\Client;
use App\Models\Company;
use App\Models\ListingPin;
use App\Models\RetentionCheck;
use App\Models\User;
use App\Notifications\RetentionQuestion;
use App\RealEstate\Listing;
use App\Retention\RetentionChecks;
use App\Retention\RetentionMode;
use App\Retention\RetentionReport;
use App\Retention\SiteState;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

class RetentionPageTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $lead;

    private User $nino;

    private User $giorgi;

    private ListingPin $pin;

    protected function setUp(): void
    {
        parent::setUp();
        RealEstateFake::fake(cards: [41 => $this->card(41)]);
        $this->at('2026-12-21 09:00');
        $this->owner = User::factory()->owner()->create();
        $this->lead = User::factory()->teamLead(Company::factory()->create(), Direction::Rent)->create();
        $this->nino = User::factory()->agent($this->lead)->create();
        $this->giorgi = User::factory()->agent($this->lead)->create();
        $this->pin = $this->take(41);
    }

    /** @return array<string, mixed> */
    private function card(int $id): array
    {
        return RealEstateFake::listing(['id' => $id, 'cluster' => null, 'deal_type' => ['id' => 2, 'slug' => 'rent', 'title' => 'rent']]);
    }

    private function at(string $time): void
    {
        $this->travelTo(CarbonImmutable::parse($time, 'Asia/Tbilisi'));
    }

    private function take(int $id): ListingPin
    {
        return app(Pins::class)->take(Listing::fromApi($this->card($id), 'ru'), $this->nino)->refresh();
    }

    /** @param  list<ClientTag>  $tags */
    private function client(array $tags = [ClientTag::Tenant]): Client
    {
        return Client::factory()->create([
            'tags' => array_map(fn (ClientTag $t) => $t->value, $tags), 'housing' => ClientHousing::Looking,
            'created_by' => $this->nino->id, 'retention_touched_at' => now(), 'retention_touched_by' => $this->nino->id,
        ]);
    }

    private function site(ListingPin $pin, SiteState $state): void
    {
        $pin->object()->firstOrFail()->forceFill(['site_state' => $state, 'site_checked_at' => now(), 'site_attempted_at' => now()])->save();
    }

    private function ask(ListingPin|Client $record): RetentionCheck
    {
        return app(RetentionChecks::class)->open($record->refresh()) ?? $this->fail('Вопрос не открылся.');
    }

    private function askAboutPin(): RetentionCheck
    {
        RetentionMode::set(RetentionMode::ASK);
        $this->at('2027-01-22 10:00');
        $this->site($this->pin, SiteState::Removed);

        return $this->ask($this->pin);
    }

    public function test_agent_sees_own_questions_and_lead_sees_the_team(): void
    {
        $check = $this->askAboutPin();
        foreach ([[$this->nino, true], [$this->lead, true], [$this->owner, true], [$this->giorgi, false]] as [$user, $sees]) {
            $this->actingAs($user);
            $page = Livewire::test(RetentionPage::class)->assertOk()->instance();
            $this->assertInstanceOf(RetentionPage::class, $page);
            $ids = array_column($page->questions(), 'id');
            $this->assertSame($sees ? [$check->id] : [], $ids, $user->role->value);
        }
    }

    public function test_page_is_hidden_from_agents_until_questions_are_on(): void
    {
        $this->actingAs($this->nino);
        $this->assertFalse(RetentionPage::canAccess());
        $this->actingAs($this->owner);
        $this->assertTrue(RetentionPage::canAccess());
        RetentionMode::set(RetentionMode::ASK);
        $this->actingAs($this->nino);
        $this->assertTrue(RetentionPage::canAccess());
    }

    public function test_answer_buttons(): void
    {
        $check = $this->askAboutPin();
        $this->actingAs($this->nino);
        Livewire::test(RetentionAnswer::class, ['type' => 'pin', 'record' => $this->pin->id])
            ->assertSee(__('retention.answers.still_object'))
            ->call('answer', 'still')
            ->assertNotified()
            ->assertDontSee(__('retention.answers.still_object'));
        $this->assertSame('still', $check->refresh()->closed_reason);
    }

    public function test_a_stranger_gets_no_buttons_and_no_effect(): void
    {
        $check = $this->askAboutPin();
        $this->actingAs($this->giorgi);
        Livewire::test(RetentionAnswer::class, ['type' => 'pin', 'record' => $this->pin->id])
            ->assertDontSee(__('retention.answers.gone_object'))
            ->call('answer', 'gone');
        $this->assertSame(RetentionCheck::WAITING, $check->refresh()->status);
    }

    public function test_untagged_client_gets_a_link_to_the_card_instead_of_still(): void
    {
        RetentionMode::set(RetentionMode::ASK);
        $client = $this->client([]);
        $this->at('2027-01-22 10:00');
        $this->ask($client);
        $this->actingAs($this->nino);

        Livewire::test(RetentionAnswer::class, ['type' => 'client', 'record' => $client->id])
            ->assertDontSee(__('retention.answers.still_client'))
            ->assertSee(ClientResource::getUrl('edit', ['record' => $client]))
            ->call('answer', 'still');
        $this->assertSame(RetentionCheck::WAITING, RetentionCheck::query()->sole()->status);
    }

    public function test_object_under_review_leaves_my_objects_and_matching_but_not_the_register(): void
    {
        $this->actingAs($this->nino);
        $client = $this->client();
        $rows = function (string $search = ''): array {
            $page = Livewire::test(MyObjects::class)->set('search', $search)->instance();
            $this->assertInstanceOf(MyObjects::class, $page);

            return $page->rows()['rows'];
        };
        $this->assertCount(1, $rows());
        $this->assertCount(1, app(Matching::class)->pinsFor($client, $this->nino));

        $this->askAboutPin();

        $this->assertCount(0, $rows());
        $this->assertCount(1, $rows('41')); // по номеру находится
        $this->assertCount(0, app(Matching::class)->pinsFor($client, $this->nino));
        Livewire::test(RegisterPage::class)->assertCanSeeTableRecords([$this->pin])->assertSee(__('retention.on_review'));
        $this->get(ListingView::getUrl(['listing' => 41]))->assertOk()->assertSee(__('retention.answers.still_object'));
    }

    public function test_client_card_shows_the_question(): void
    {
        RetentionMode::set(RetentionMode::ASK);
        $client = $this->client();
        $this->at('2027-01-22 10:00');
        $this->ask($client);

        $this->actingAs($this->nino)->get(ClientResource::getUrl('view', ['record' => $client]))
            ->assertOk()->assertSee(__('retention.answers.still_client'));
    }

    public function test_report_tells_what_would_happen_and_changes_nothing(): void
    {
        $gone = $this->take(42);     // карточки в Real Estate нет — вероятно, снято
        $removed = $this->take(43);
        $live = $this->take(44);
        $agreed = $this->take(45);
        app(Pins::class)->saveAgreement($agreed, ['agreed_price' => '500', 'agreed_currency' => 'USD', 'commission_kind' => 'percent', 'commission_percent' => 50], $this->nino);
        $tenant = $this->client();
        $untagged = $this->client([]);
        $this->client([ClientTag::Seller]);
        RetentionMode::set(RetentionMode::REPORT);
        $this->at('2027-01-22 10:00');
        $this->site($removed, SiteState::Removed);
        $this->site($live, SiteState::Active);
        $fresh = $this->client();
        $before = [DB::table('listing_pins')->orderBy('id')->get()->toJson(), DB::table('clients')->orderBy('id')->get()->toJson()];

        $this->actingAs($this->owner);
        $groups = [];
        foreach (app(RetentionReport::class)->rows() as $row) {
            $groups[$row['type'].$row['id']] = $row['group'];
        }
        ksort($groups);
        $expected = [
            'pin'.$this->pin->id => 'stay', 'pin'.$gone->id => 'delete', 'pin'.$removed->id => 'delete', 'pin'.$live->id => 'stay',
            'pin'.$agreed->id => 'protected', 'client'.$tenant->id => 'delete', 'client'.$untagged->id => 'no_tag',
        ];
        ksort($expected);
        $this->assertSame($expected, $groups);
        $this->assertArrayNotHasKey('client'.$fresh->id, $groups);

        Livewire::test(RetentionPage::class)->set('tab', 'report')->assertOk()->assertSee(__('retention.report.groups.delete'))->assertSee(__('retention.report.asked', ['count' => 7]));
        $this->assertSame($before, [DB::table('listing_pins')->orderBy('id')->get()->toJson(), DB::table('clients')->orderBy('id')->get()->toJson()]);
        $this->assertSame(0, RetentionCheck::query()->count());
    }

    public function test_in_ask_mode_an_unanswered_site_is_unknown_not_removed(): void
    {
        RetentionMode::set(RetentionMode::ASK);
        $this->take(42);
        $this->at('2027-01-22 10:00');

        $this->assertSame(['unknown', 'unknown'], array_column(app(RetentionReport::class)->rows(), 'group'));
    }

    public function test_report_is_only_for_the_owner(): void
    {
        RetentionMode::set(RetentionMode::ASK);
        foreach ([$this->nino, $this->lead] as $user) {
            $this->actingAs($user);
            Livewire::test(RetentionPage::class)->set('tab', 'report')
                ->assertDontSee(__('retention.report.title'))
                ->assertDontSee(__('retention.report.groups.delete'));
        }
    }

    public function test_cards_show_no_empty_frame_to_those_who_cannot_answer(): void
    {
        RetentionMode::set(RetentionMode::ASK);
        $client = $this->client();
        $this->at('2027-01-22 10:00');
        $check = $this->ask($client);

        $this->actingAs($this->nino);
        $this->assertTrue(RetentionAnswer::shownFor(RetentionCheck::CLIENT, $client->id, $this->nino));
        $this->assertFalse(RetentionAnswer::shownFor(RetentionCheck::CLIENT, $client->id, $this->giorgi));
        $page = $this->actingAs($this->giorgi)->get(ClientResource::getUrl('view', ['record' => $client]));
        $this->assertStringNotContainsString('retention-answer', (string) $page->getContent());
        $this->assertSame(RetentionCheck::WAITING, $check->refresh()->status);
    }

    public function test_question_does_not_invent_the_site_of_an_old_object(): void
    {
        $check = $this->askAboutPin();
        $this->pin->object()->firstOrFail()->forceFill(['source' => null])->save();
        foreach (['ru', 'en', 'ka'] as $locale) {
            $text = (new RetentionQuestion($check))->text($locale);
            $this->assertStringNotContainsString('ss.ge', $text);
            $this->assertStringNotContainsString('MyHome', $text);
            $this->assertStringNotContainsString('retention.', $text);
        }
    }
}
