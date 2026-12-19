<?php

namespace App\Console\Commands;

use App\Money\NbgRates;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Курс доллара НБГ: загрузить и сохранить (курс на завтра НБГ публикует около 17:00). */
class FetchNbgRates extends Command
{
    private const FRESH_DAYS = 2;

    protected $signature = 'rates:nbg';

    protected $description = 'Загрузить курс доллара Национального банка Грузии';

    public function handle(NbgRates $rates): int
    {
        try {
            $rate = $rates->fetch();
        } catch (Throwable $e) {
            // Задание ежечасное, а НБГ иногда рвёт соединение: пока курс свежий, сбой часа — только в лог сервера.
            if ($this->rateIsFresh($rates)) {
                Log::channel('daily')->warning('НБГ: курс не загружен, остаётся прежний: '.$e->getMessage());
                $this->warn($e->getMessage());

                return self::SUCCESS;
            }
            report($e);
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("1 USD = {$rate->rate} GEL с {$rate->valid_on->toDateString()}");

        return self::SUCCESS;
    }

    /** Действующему курсу не больше FRESH_DAYS дней (с запасом на выходные, когда НБГ может не публиковать). */
    private function rateIsFresh(NbgRates $rates): bool
    {
        $validOn = $rates->today()?->valid_on;

        return $validOn !== null
            && $validOn->toDateString() >= Carbon::now((string) config('crm.timezone'))->subDays(self::FRESH_DAYS)->toDateString();
    }
}
