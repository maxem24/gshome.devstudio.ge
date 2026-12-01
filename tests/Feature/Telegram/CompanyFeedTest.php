<?php

namespace Tests\Feature\Telegram;

use App\Crm\Deals;
use App\Crm\Journal;
use App\Crm\Pins;
use App\Crm\Viewings;
use App\Enums\Direction;
use App\Enums\ViewingOutcome;
use App\Jobs\DeliverTelegramMessage;
use App\Models\Client;
use App\Models\Company;
use App\Models\Deal;
use App\Models\TelegramMessage;
use App\Models\User;
use App\Models\Viewing;
use App\RealEstate\Exceptions\RealEstateException;
use App\RealEstate\Listing;
use App\Telegram\Delivery;
use App\Telegram\Messages\CompanyMessage;
use App\Telegram\Telegram;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

class CompanyFeedTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $lead;

    private User $nino;

    private Deal $deal;

    protected function setUp(): void
    {
        parent::setUp();
        config(['telegram.token' => 'test-token']);
        RealEstateFake::configure();
        RealEstateFake::fake(cards: [41 => RealEstateFake::listing([
            'id' => 41, 'address' => 'Dadiani st. 31',
            'contact' => ['phone_e164' => '+995500500500'],
        ])]);
        Queue::fake();

        $this->company = Company::factory()->create(['name' => 'GS']);
        $this->company->forceFill(['telegram_chat_id' => -500, 'telegram_locale' => 'ru'])->save();
        $this->lead = User::factory()->teamLead($this->company, Direction::Sale)->create(['name' => 'Giorgi Lead']);
        $this->nino = User::factory()->agent($this->lead)->create(['name' => 'Nino Beridze']);
        $listing = Listing::fromApi(RealEstateFake::listing([
            'id' => 41, 'deal_type' => ['id' => 1, 'slug' => 'sale', 'title' => 'sale'],
        ]), 'ru');
        $pin = app(Pins::class)->take($listing, $this->nino);
        $client = Client::factory()->create(['phone_e164' => '+995501501501']);
        $this->deal = app(Deals::class)->open($pin, $client, $this->nino);
        TelegramMessage::query()->delete();
        Queue::fake();
    }

    /** Http::fake дописывает заглушки, и первая подходящая побеждает: новый сценарий — на чистой фабрике. */
    private function freshHttp(): void
    {
        Http::swap(new HttpFactory);
        Cache::flush();
    }

    private function schedule(): Viewing
    {
        return app(Viewings::class)->schedule($this->deal, now()->addDay()->setTime(20, 0), null, $this->nino);
    }

    private function row(string $event = 'viewing.scheduled'): TelegramMessage
    {
        $row = TelegramMessage::query()->where('kind', 'company')
            ->whereHas('company')->whereIn('activity_id', DB::table('activity_log')->where('event', $event)->pluck('id'))->first();
        $this->assertNotNull($row);

        return $row;
    }

    private function html(TelegramMessage $row): string
    {
        $message = CompanyMessage::render($row);
        $this->assertNotNull($message);

        return $message->html;
    }

    public function test_viewing_posts_card_with_phones(): void
    {
        $this->schedule();

        $this->assertSame(1, TelegramMessage::query()->where('kind', 'company')->count());
        Queue::assertPushed(DeliverTelegramMessage::class);
        $html = $this->html($this->row());
        $this->assertStringContainsString('📅 Nino Beridze (команда Giorgi) · показ', $html);
        $this->assertStringContainsString('მეპ: 500500500', $html);
        $this->assertStringContainsString('კლი: 501501501', $html);
        $this->assertStringContainsString('მის: Dadiani st. 31', $html);
        $this->assertStringContainsString('დრო: '.now()->addDay()->format('d.m').', 20:00', $html);
        $this->assertStringNotContainsString('თან:', $html);
        $this->assertStringContainsString('/deals/', $html);
    }

    public function test_partner_other_company_posts_to_both(): void
    {
        $other = Company::factory()->create();
        $other->forceFill(['telegram_chat_id' => -600])->save();
        $partner = User::factory()->teamLead($other, Direction::Sale)->create(['name' => 'Pavle Giorgobiani']);
        $this->deal->forceFill(['partner_user_id' => $partner->id])->save();

        $this->schedule();

        $this->assertEqualsCanonicalizing([-500, -600], TelegramMessage::query()->where('kind', 'company')->pluck('chat_id')->all());
        foreach (TelegramMessage::query()->where('kind', 'company')->get() as $row) {
            $html = $this->html($row);
            $this->assertStringContainsString('კლი: 501501501', $html);
            $this->assertStringContainsString('+ Pavle Giorgobiani', $html);
        }
    }

    public function test_partner_in_same_company_posts_once(): void
    {
        $partner = User::factory()->agent($this->lead)->create();
        $this->deal->forceFill(['partner_user_id' => $partner->id])->save();

        $this->schedule();

        $this->assertSame(1, TelegramMessage::query()->where('kind', 'company')->count());
    }

    public function test_partner_line_price_slash_share(): void
    {
        $partner = User::factory()->agent($this->lead)->create(['name' => 'Pavle']);
        $this->deal->forceFill(['partner_user_id' => $partner->id, 'price' => '1200.00', 'price_currency' => 'GEL', 'amount' => '1500.00', 'currency' => 'GEL', 'partner_share' => '300.00'])->save();

        $this->schedule();

        $html = $this->html($this->row());
        $this->assertStringContainsString("თან: 1200/300\n+ Pavle", $html);
    }

    public function test_partner_with_price_and_no_share_shows_price_only(): void
    {
        $partner = User::factory()->agent($this->lead)->create(['name' => 'Pavle']);
        app(Deals::class)->setPartner($this->deal, $partner, $this->nino);
        app(Deals::class)->updateIntake($this->deal->fresh(), [], '1200', 'GEL', $this->nino);
        TelegramMessage::query()->delete();

        $this->schedule();

        $html = $this->html($this->row());
        $this->assertStringContainsString("თან: 1200\n+ Pavle", $html);
        $this->assertStringNotContainsString('1200/', $html);
    }

    public function test_rescheduled_card_names_old_time(): void
    {
        $viewing = $this->schedule();
        TelegramMessage::query()->delete();
        $old = $viewing->scheduled_at;
        app(Viewings::class)->reschedule($viewing, now()->addDays(2)->setTime(18, 30), $this->nino);

        $html = $this->html($this->row('viewing.rescheduled'));
        $this->assertStringContainsString('показ перенесён, было '.$old->copy()->timezone(config('crm.timezone'))->format('d.m, H:i'), $html);
        $this->assertStringContainsString('18:30', $html);
    }

    public function test_opened_and_stage_changed_render(): void
    {
        $other = Deal::query()->whereKey($this->deal->id)->firstOrFail();
        Journal::record(Journal::DEAL_OPENED, $other, [], $this->nino);
        Journal::record(Journal::DEAL_STAGE_CHANGED, $other, ['from' => 'call', 'to' => 'call'], $this->nino);

        $opened = $this->html($this->row('deal.opened'));
        $this->assertStringContainsString('Nino Beridze', $opened);
        $this->assertStringContainsString('открыл(а) сделку по объекту', $opened);
        $this->assertStringContainsString('#41', $opened);
        $this->assertStringContainsString('этап', $this->html($this->row('deal.stage_changed')));
    }

    public function test_rollback_posts_nothing(): void
    {
        try {
            DB::transaction(function (): void {
                Journal::record(Journal::DEAL_LOST, $this->deal, [], $this->nino);
                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(0, TelegramMessage::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_demo_and_backdated_post_nothing(): void
    {
        Journal::record(Journal::DEAL_LOST, $this->deal, [], $this->nino, now()->subDay());
        Telegram::muted(fn () => Journal::record(Journal::DEAL_LOST, $this->deal, [], $this->nino));

        $this->assertSame(0, TelegramMessage::query()->count());
    }

    public function test_pin_events_not_posted(): void
    {
        Journal::record(Journal::PIN_TAKEN, $this->deal->pin, [], $this->nino);
        Journal::record(Journal::DEAL_INTAKE_CHANGED, $this->deal, [], $this->nino);

        $this->assertSame(0, TelegramMessage::query()->count());
    }

    public function test_other_events_render_one_liners_without_free_text(): void
    {
        Journal::record(Journal::DEAL_LOST, $this->deal, ['reason' => 'SECRET reason'], $this->nino);
        $this->deal->forceFill(['lost_reason' => 'SECRET reason'])->save();
        Journal::record(Journal::DEAL_WON, $this->deal, ['amount' => '1200.00', 'currency' => 'GEL'], $this->nino);

        $lost = $this->html($this->row('deal.lost'));
        $won = $this->html($this->row('deal.won'));
        $this->assertStringNotContainsString('SECRET', $lost);
        $this->assertStringContainsString('Nino Beridze', $lost);
        $this->assertStringContainsString('1200.00 GEL', $won);
    }

    public function test_outcome_event_names_outcome(): void
    {
        $viewing = $this->schedule();
        app(Viewings::class)->recordOutcome($viewing, ViewingOutcome::Disliked, $this->nino);

        $this->assertStringContainsString('Клиенту не понравилось', $this->html($this->row('viewing.outcome')));
    }

    public function test_real_estate_down_posts_without_address_after_3_failures(): void
    {
        $this->freshHttp();
        Http::fake(['*/listings/41*' => Http::response([], 500)]);
        $this->schedule();
        $row = $this->row();

        foreach ([1, 2] as $n) {
            try {
                CompanyMessage::render($row);
                $this->fail('expected a retry');
            } catch (RealEstateException) {
                $this->assertSame($n, $row->fresh()->api_failures);
            }
        }

        // Третий сбой — повторов больше нет: карточка уходит без адреса и телефона объекта.
        $html = $this->html($row->fresh());
        $this->assertSame(3, $row->fresh()->api_failures);
        $this->assertStringNotContainsString('მის:', $html);
        $this->assertStringNotContainsString('მეპ:', $html);
        $this->assertStringContainsString('კლი: 501501501', $html);

        // Дальше API не трогаем.
        $this->freshHttp();
        Http::fake();
        $this->html($row->fresh());
        Http::assertNothingSent();
    }

    public function test_listing_404_posts_without_address_no_retry(): void
    {
        $this->freshHttp();
        RealEstateFake::fake(cards: []);
        $this->schedule();
        $row = $this->row();

        $html = $this->html($row);

        $this->assertStringNotContainsString('მის:', $html);
        $this->assertStringNotContainsString('მეპ:', $html);
        $this->assertStringContainsString('კლი: 501501501', $html);
        $this->assertSame(0, $row->fresh()->api_failures);
    }

    public function test_html_in_names_escaped(): void
    {
        $this->nino->forceFill(['name' => '<b>Nino</b> & Co'])->save();
        $this->schedule();

        $html = $this->html($this->row());
        $this->assertStringContainsString('&lt;b&gt;Nino&lt;/b&gt; &amp; Co', $html);
        $this->assertStringNotContainsString('<b>Nino', $html);
    }

    public function test_archived_company_gets_nothing(): void
    {
        $this->company->forceFill(['archived_at' => now()])->save();

        $this->schedule();

        $this->assertSame(0, TelegramMessage::query()->count());
    }

    public function test_company_without_chat_gets_nothing(): void
    {
        $this->company->forceFill(['telegram_chat_id' => null])->save();

        $this->schedule();

        $this->assertSame(0, TelegramMessage::query()->count());
    }

    public function test_feed_failure_does_not_break_action(): void
    {
        Exceptions::fake();
        config(['telegram.company_events' => 'broken']);

        $viewing = $this->schedule();

        $this->assertDatabaseHas('viewings', ['id' => $viewing->id]);
        Exceptions::assertReported(\TypeError::class);
    }

    public function test_job_sends_company_message_through_delivery(): void
    {
        $this->schedule();
        $this->freshHttp();
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 9]]),
            '*' => Http::response(['data' => RealEstateFake::listing(['id' => 41])]),
        ]);
        $row = $this->row();

        (new DeliverTelegramMessage($row->id))->handle(app(Delivery::class));

        $this->assertSame(TelegramMessage::SENT, $row->fresh()->status);
    }

    public function test_removed_partner_company_message_is_skipped_unsent(): void
    {
        $other = Company::factory()->create();
        $other->forceFill(['telegram_chat_id' => -600])->save();
        $partner = User::factory()->teamLead($other, Direction::Sale)->create();
        $this->deal->forceFill(['partner_user_id' => $partner->id])->save();
        $this->schedule();
        $this->freshHttp();
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 9]]),
            '*' => Http::response(['data' => RealEstateFake::listing(['id' => 41])]),
        ]);
        $row = TelegramMessage::query()->where('company_id', $other->id)->sole();

        app(Deals::class)->removePartner($this->deal->fresh(), 'manual', $this->nino);
        (new DeliverTelegramMessage($row->id))->handle(app(Delivery::class));

        $this->assertSame(TelegramMessage::SKIPPED, $row->fresh()->status);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'api.telegram.org'));
    }
}
