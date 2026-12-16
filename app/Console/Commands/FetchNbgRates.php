<?php

namespace App\Console\Commands;

use App\Money\NbgRates;
use Illuminate\Console\Command;
use Throwable;

/** Курс доллара НБГ: загрузить и сохранить (курс на завтра НБГ публикует около 17:00). */
class FetchNbgRates extends Command
{
    protected $signature = 'rates:nbg';

    protected $description = 'Загрузить курс доллара Национального банка Грузии';

    public function handle(NbgRates $rates): int
    {
        try {
            $rate = $rates->fetch();
        } catch (Throwable $e) {
            report($e);
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("1 USD = {$rate->rate} GEL с {$rate->valid_on->toDateString()}");

        return self::SUCCESS;
    }
}
