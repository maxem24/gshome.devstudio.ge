<?php

namespace App\Notifications;

use App\Models\User;
use App\Models\Viewing;
use App\Notifications\Channels\TelegramChannel;
use App\Notifications\Concerns\DescribesViewingForTelegram;
use App\Telegram\Contracts\ToTelegram;
use App\Telegram\OutgoingMessage;
use Filament\Notifications\Notification;
use Illuminate\Notifications\Notification as BaseNotification;

/** Напоминание агенту о показе. Без имени и телефона клиента — только объект и время. */
final class ViewingReminder extends BaseNotification implements ToTelegram
{
    use DescribesViewingForTelegram;

    public const BEFORE_24H = 'before_24h';

    public const BEFORE_2H = 'before_2h';

    /** Прежние виды: строки остались в viewing_reminders, новые не создаются. */
    public const BEFORE = 'before';

    public const DAY_OF = 'day_of';

    public const OVERDUE = 'overdue';

    public function __construct(public readonly Viewing $viewing, public readonly string $kind) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return $notifiable instanceof User && $notifiable->canReceiveTelegram() ? ['database', TelegramChannel::class] : ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(User $notifiable): array
    {
        $locale = $notifiable->locale->value;
        $at = $this->viewing->scheduled_at->copy()->timezone(config('crm.timezone'));

        return Notification::make()
            ->title(__('gshome.crm.reminders.'.$this->kind, [
                'time' => $at->format('H:i'),
                'date' => $at->format('d.m.Y'),
                'listing' => $this->viewing->deal->pin->listing_id,
            ], $locale))
            ->warning()
            ->getDatabaseMessage();
    }

    public function toTelegram(User $notifiable): ?OutgoingMessage
    {
        $viewing = self::openViewing($this->viewing->id);
        if ($viewing === null || $viewing->outcome !== null || ! in_array($this->kind, [self::BEFORE_24H, self::BEFORE_2H], true)) {
            return null;
        }

        $text = __('telegram.personal.reminder_'.($this->kind === self::BEFORE_24H ? '24h' : '2h'), [
            'listing' => $this->listingLabel($viewing),
        ] + $this->when($viewing->scheduled_at), $notifiable->locale->value);

        return new OutgoingMessage($text."\n".$this->dealLink($viewing, $notifiable));
    }

    /** @param  array<string, mixed>  $payload */
    public static function fromTelegramPayload(array $payload): ?static
    {
        $viewing = self::openViewing($payload['viewing_id'] ?? null);

        return $viewing === null || ! is_string($payload['kind'] ?? null) ? null : new self($viewing, $payload['kind']);
    }

    /** @return array<string, mixed> */
    public function telegramPayload(): array
    {
        return ['viewing_id' => $this->viewing->id, 'kind' => $this->kind];
    }
}
