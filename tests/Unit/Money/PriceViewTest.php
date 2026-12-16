<?php

namespace Tests\Unit\Money;

use App\Models\ExchangeRate;
use App\Money\PriceView;
use Tests\TestCase;

class PriceViewTest extends TestCase
{
    private ExchangeRate $rate;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('ru');
        $this->rate = new ExchangeRate(['currency' => 'USD', 'rate' => '2.5000', 'valid_on' => '2026-12-17']);
    }

    public function test_portal_amount_in_chosen_currency_with_nbg_conversion_below(): void
    {
        $usd = PriceView::make(90000.0, 243000.0, false, 'USD', $this->rate);
        $this->assertSame('$90 000', $usd->main);
        $this->assertSame('≈ 225 000 ₾ · курс НБГ 1 $ = 2.5 ₾, 17.12', $usd->note);
        $this->assertFalse($usd->converted);

        $gel = PriceView::make(90000.0, 243000.0, false, 'GEL', $this->rate);
        $this->assertSame('243 000 ₾', $gel->main);
        $this->assertSame('≈ $97 200 · курс НБГ 1 $ = 2.5 ₾, 17.12', $gel->note);
    }

    public function test_missing_amount_is_converted_and_marked(): void
    {
        $view = PriceView::make(800.0, null, true, 'GEL', $this->rate);
        $this->assertSame('≈ 2 000 ₾ / мес', $view->main);
        $this->assertSame('пересчёт по курсу НБГ 1 $ = 2.5 ₾, 17.12 · на портале $800', $view->note);
        $this->assertTrue($view->converted);
    }

    public function test_without_rate_shows_what_portal_has(): void
    {
        $this->assertSame('$800 / мес', PriceView::make(800.0, null, true, 'USD', null)->main);
        $this->assertNull(PriceView::make(800.0, null, true, 'USD', null)->note);
        $this->assertSame('2 000 ₾', PriceView::make(null, 2000.0, false, 'USD', null)->main);
        $this->assertSame('цена не указана', PriceView::make(null, null, false, 'GEL', $this->rate)->main);
    }
}
