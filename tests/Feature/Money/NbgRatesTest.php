<?php

namespace Tests\Feature\Money;

use App\Models\ExchangeRate;
use App\Models\User;
use App\Money\NbgRates;
use App\RealEstate\Listing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Tests\Support\RealEstateFake;
use Tests\TestCase;

class NbgRatesTest extends TestCase
{
    use RefreshDatabase;

    private function fakeNbg(string $rate = '2.5861', string $from = '2026-12-17T00:00:00.000Z'): void
    {
        Http::fake(['nbg.gov.ge/*' => Http::response([[
            'date' => $from,
            'currencies' => [['code' => 'USD', 'quantity' => 1, 'rate' => (float) $rate, 'validFromDate' => $from]],
        ]])]);
    }

    public function test_command_stores_rate_once_per_date(): void
    {
        $this->fakeNbg();
        $this->artisan('rates:nbg')->assertSuccessful();
        $this->artisan('rates:nbg')->assertSuccessful();

        $this->assertSame(1, ExchangeRate::query()->count());
        $row = ExchangeRate::query()->firstOrFail();
        $this->assertSame('2.5861', $row->rate);
        $this->assertSame('2026-12-17', $row->valid_on->toDateString());
    }

    public function test_command_fails_on_bad_answer_and_keeps_old_rate(): void
    {
        ExchangeRate::query()->create(['currency' => 'USD', 'rate' => '2.6000', 'valid_on' => '2026-12-16']);
        Http::fake(['nbg.gov.ge/*' => Http::response('oops', 500)]);

        $this->artisan('rates:nbg')->assertFailed();
        $this->assertSame(1, ExchangeRate::query()->count());
    }

    public function test_today_takes_latest_rate_already_in_force(): void
    {
        Carbon::setTestNow('2026-12-16 18:00:00');
        ExchangeRate::query()->create(['currency' => 'USD', 'rate' => '2.6000', 'valid_on' => '2026-12-16']);
        ExchangeRate::query()->create(['currency' => 'USD', 'rate' => '2.5861', 'valid_on' => '2026-12-17']);

        $this->assertSame('2.6000', app(NbgRates::class)->today()?->rate);
    }

    public function test_listing_price_follows_employee_currency(): void
    {
        app()->setLocale('ru');
        Carbon::setTestNow('2026-12-17 12:00:00');
        ExchangeRate::query()->create(['currency' => 'USD', 'rate' => '2.5000', 'valid_on' => '2026-12-17']);
        $listing = Listing::fromApi(RealEstateFake::listing(), 'ru');

        $this->assertSame('$90 000', $listing->price(User::factory()->make(['price_currency' => 'USD']))->main);
        $this->assertSame('243 000 ₾', $listing->price(User::factory()->make(['price_currency' => 'GEL']))->main);
    }

    public function test_employee_switches_currency(): void
    {
        $user = User::factory()->create();
        $this->assertSame('USD', $user->refresh()->price_currency);

        $this->actingAs($user)->from('/admin/listings')->post(route('price.currency'), ['currency' => 'GEL'])
            ->assertRedirect('/admin/listings');
        $this->assertSame('GEL', $user->refresh()->price_currency);

        $this->actingAs($user)->post(route('price.currency'), ['currency' => 'EUR'])->assertSessionHasErrors('currency');
        $this->assertSame('GEL', $user->refresh()->price_currency);
    }

    /** Bugsnag 17–19.12: НБГ иногда рвёт соединение; задание ежечасное — при свежем курсе это не ошибка. */
    public function test_one_failed_hour_with_fresh_rate_is_quiet_success(): void
    {
        $this->travelTo(Carbon::parse('2026-12-19 10:10', 'Asia/Tbilisi'));
        ExchangeRate::query()->create(['currency' => 'USD', 'rate' => '2.6000', 'valid_on' => '2026-12-19']);
        Http::fake(fn () => throw new ConnectionException('Connection reset by peer'));
        Exceptions::fake();

        $this->artisan('rates:nbg')->assertSuccessful();

        Exceptions::assertNothingReported();
    }

    public function test_failure_with_stale_rate_is_reported(): void
    {
        $this->travelTo(Carbon::parse('2026-12-19 10:10', 'Asia/Tbilisi'));
        ExchangeRate::query()->create(['currency' => 'USD', 'rate' => '2.6000', 'valid_on' => '2026-12-15']);
        Http::fake(fn () => throw new ConnectionException('Connection reset by peer'));
        Exceptions::fake();

        $this->artisan('rates:nbg')->assertFailed();

        Exceptions::assertReported(ConnectionException::class);
    }
}
