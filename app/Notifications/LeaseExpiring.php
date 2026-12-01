<?php

namespace App\Notifications;

use App\Enums\DealStatus;
use App\Filament\Resources\Deals\DealResource;
use App\Models\Deal;
use App\Models\User;
use App\Notifications\Channels\TelegramChannel;
use App\Telegram\Contracts\ToTelegram;
use App\Telegram\OutgoingMessage;
use Filament\Notifications\Notification;
use Illuminate\Notifications\Notification as BaseNotification;

/** До конца аренды ~30 дней. Объект, дата и ссылка; имени и телефона клиента здесь нет по построению. */
final class LeaseExpiring extends BaseNotification implements ToTelegram
{
    public function __construct(public readonly Deal $deal) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return $notifiable instanceof User && $notifiable->canReceiveTelegram() ? ['database', TelegramChannel::class] : ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(User $notifiable): array
    {
        return Notification::make()
            ->title(__('gshome.crm.reminders.lease_expiring', $this->when($this->deal) + ['listing' => $this->deal->pin->listing_id], $notifiable->locale->value))
            ->warning()
            ->getDatabaseMessage();
    }

    /** Договор уже продлили или сделку поправили — устаревшее сообщение не уходит. */
    public function toTelegram(User $notifiable): ?OutgoingMessage
    {
        $deal = self::activeLease($this->deal->id);
        if ($deal === null) {
            return null;
        }

        $locale = $notifiable->locale->value;
        $title = $deal->pin->object?->title;
        $listing = ($title !== null && $title !== '' ? e($title).' ' : '').'(#'.$deal->pin->listing_id.')';
        $text = __('telegram.personal.lease_expiring', $this->when($deal) + ['listing' => $listing], $locale);
        $link = '<a href="'.e(DealResource::getUrl('view', ['record' => $deal])).'">'.e(__('telegram.personal.open_deal', [], $locale)).'</a>';

        return new OutgoingMessage($text."\n".$link);
    }

    /** @param  array<string, mixed>  $payload */
    public static function fromTelegramPayload(array $payload): ?static
    {
        $deal = self::activeLease($payload['deal_id'] ?? null);

        return $deal === null ? null : new self($deal);
    }

    /** @return array<string, mixed> */
    public function telegramPayload(): array
    {
        return ['deal_id' => $this->deal->id];
    }

    private static function activeLease(mixed $id): ?Deal
    {
        $deal = Deal::query()->with('pin.object')->find($id);

        return $deal !== null && $deal->status === DealStatus::Won && $deal->lease_ends_on !== null ? $deal : null;
    }

    /** @return array{days: int, date: string} */
    private function when(Deal $deal): array
    {
        $end = $deal->lease_ends_on;
        $today = now(config('crm.timezone'))->startOfDay();

        return [
            'days' => $end === null ? 0 : max(0, (int) $today->diffInDays($end->copy()->startOfDay(), false)),
            'date' => $end?->format('d.m') ?? '',
        ];
    }
}
