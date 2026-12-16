<?php

namespace App\Money;

use App\Models\ExchangeRate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Курс доллара Национального банка Грузии. Загрузка — командой `rates:nbg` по расписанию;
 * экраны читают последний курс, действующий на сегодня, из своей таблицы и в НБГ не ходят.
 */
final class NbgRates
{
    public const string CURRENCY = 'USD';

    /** Загрузить курс из НБГ и сохранить; вернуть сохранённую запись. */
    public function fetch(): ExchangeRate
    {
        $response = Http::timeout(15)->retry(2, 500, throw: false)
            ->get((string) config('services.nbg.url'), ['currencies' => self::CURRENCY]);
        if (! $response->successful()) {
            throw new RuntimeException('НБГ ответил '.$response->status());
        }

        $row = collect((array) $response->json('0.currencies'))->firstWhere('code', self::CURRENCY);
        $rate = is_array($row) ? (float) ($row['rate'] ?? 0) / max(1, (int) ($row['quantity'] ?? 1)) : 0.0;
        $from = is_array($row) ? ($row['validFromDate'] ?? null) : null;
        if ($rate <= 0 || ! is_string($from)) {
            throw new RuntimeException('В ответе НБГ нет курса '.self::CURRENCY);
        }

        // validFromDate — полночь даты действия в UTC ("2026-12-17T00:00:00.000Z"): берём саму дату.
        return ExchangeRate::query()->updateOrCreate(
            ['currency' => self::CURRENCY, 'valid_on' => substr($from, 0, 10)],
            ['rate' => number_format($rate, 4, '.', '')],
        );
    }

    /** Курс, действующий сегодня по времени CRM; null — ни одного курса ещё не загружено. */
    public function today(): ?ExchangeRate
    {
        return once(fn (): ?ExchangeRate => ExchangeRate::query()
            ->where('currency', self::CURRENCY)
            ->whereDate('valid_on', '<=', Carbon::now((string) config('crm.timezone'))->toDateString())
            ->orderByDesc('valid_on')
            ->first());
    }
}
