<?php

namespace App\Retention;

use App\Models\CrmSetting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Режим сроков хранения: off — ничего; report — только отчёт владельцу; ask — вопросы агентам.
 * Удаления нет ни в одном режиме (этап 1).
 */
final class RetentionMode
{
    public const OFF = 'off';

    public const REPORT = 'report';

    public const ASK = 'ask';

    public const ALL = [self::OFF, self::REPORT, self::ASK];

    private const KEY = 'retention';

    /** @phpstan-impure */
    public static function current(): string
    {
        $mode = self::value()['mode'] ?? null;

        return in_array($mode, self::ALL, true) ? $mode : self::OFF;
    }

    /**
     * День последнего включения вопросов: старые записи считаем не раньше него. Пауза сроков не съедает.
     *
     * @phpstan-impure
     */
    public static function askedSince(): ?CarbonImmutable
    {
        $since = self::value()['asked_since'] ?? null;

        return is_string($since) ? CarbonImmutable::parse($since)->setTimezone(config('crm.timezone')) : null;
    }

    /**
     * Вопросы включены — и до конца транзакции не выключатся: иначе вопрос, заданный в момент выключения,
     * остался бы висеть, а объект — спрятанным.
     *
     * @phpstan-impure
     */
    public static function holdAsk(): bool
    {
        CrmSetting::query()->whereKey(self::KEY)->sharedLock()->first();

        return self::current() === self::ASK;
    }

    public static function set(string $mode): void
    {
        if (! in_array($mode, self::ALL, true)) {
            throw new InvalidArgumentException("Unknown retention mode: {$mode}.");
        }
        DB::transaction(function () use ($mode): void {
            CrmSetting::query()->whereKey(self::KEY)->lockForUpdate()->first();
            $value = ['mode' => $mode] + self::value();
            if ($mode === self::ASK && self::current() !== self::ASK) {
                $value['asked_since'] = now()->toIso8601String();
            }
            CrmSetting::query()->updateOrCreate(['key' => self::KEY], ['value' => $value]);
            if ($mode !== self::ASK) {
                RetentionChecks::closeAll(); // выключили — объекты возвращаются агентам
            }
        });
    }

    /** @return array<string, mixed> */
    private static function value(): array
    {
        $value = CrmSetting::query()->find(self::KEY)?->value;

        return is_array($value) ? $value : [];
    }
}
