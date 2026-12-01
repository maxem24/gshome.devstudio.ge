<?php

namespace App\Jobs;

use App\Models\TelegramMessage;
use App\Telegram\Contracts\ToTelegram;
use App\Telegram\Delivery;
use App\Telegram\OutgoingMessage;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Отправка одного сообщения Telegram. Берёт id строки учёта, а не текст: сообщение собирается при отправке,
 * и текст с телефонами не попадает ни в Redis, ни в Horizon, ни в failed_jobs.
 */
class DeliverTelegramMessage implements ShouldQueue
{
    use Queueable;

    /** Сколько раз можно упасть с исключением; 429 и «чат переехал» (release) сюда не считаются. */
    public int $maxExceptions = 3;

    public function __construct(public readonly int $rowId)
    {
        $this->onQueue('telegram');
    }

    /** @return list<int> секунды между повторами после исключения: короткий сбой Telegram не съедает все попытки сразу */
    public function backoff(): array
    {
        return [10, 60, 300];
    }

    public function retryUntil(): CarbonInterface
    {
        return now()->addMinutes(config()->integer('telegram.send_retry_minutes', 60));
    }

    public function handle(Delivery $delivery): void
    {
        $row = TelegramMessage::query()->find($this->rowId);
        if ($row === null) {
            return;
        }

        $delivery->deliver($row, fn () => $this->render($row), fn (int $seconds) => $this->release($seconds));
    }

    /** Повторы кончились или джоба упала: строка не должна остаться «ждёт». */
    public function failed(Throwable $e): void
    {
        TelegramMessage::query()->whereKey($this->rowId)->where('status', TelegramMessage::PENDING)
            ->update(['status' => TelegramMessage::FAILED, 'error' => 'gave up: '.class_basename($e)]);
    }

    private function render(TelegramMessage $row): ?OutgoingMessage
    {
        return match ($row->kind) {
            TelegramMessage::KIND_PERSONAL => $this->renderPersonal($row),
            // TODO(Task 9): заменить на CompanyMessage::render($row).
            TelegramMessage::KIND_COMPANY => $this->skipCompany($row),
            default => new OutgoingMessage(e(__('telegram.chat.test', [], ($row->company_id !== null ? $row->company->telegram_locale : null) ?? $row->user?->locale->value ?? config()->string('app.locale')))),
        };
    }

    private function renderPersonal(TelegramMessage $row): ?OutgoingMessage
    {
        $type = $row->notification_type;
        if ($row->user === null || $type === null || ! is_subclass_of($type, ToTelegram::class)) {
            return null;
        }

        return $type::fromTelegramPayload($row->notification_payload ?? [])?->toTelegram($row->user);
    }

    /** Пока нет CompanyMessage: null — Delivery пометит строку skipped. */
    private function skipCompany(TelegramMessage $row): null
    {
        return null;
    }
}
