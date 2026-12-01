<?php

namespace App\Notifications;

use App\Enums\ViewingOutcome;
use App\Models\User;
use App\Models\Viewing;
use App\Notifications\Channels\TelegramChannel;
use App\Notifications\Concerns\DescribesViewingForTelegram;
use App\Telegram\Contracts\ToTelegram;
use App\Telegram\OutgoingMessage;
use Filament\Notifications\Notification;
use Illuminate\Notifications\Notification as BaseNotification;

/** Просьба внести итог показа. Без имени и телефона клиента — только объект и время. */
final class ViewingOutcomeRequest extends BaseNotification implements ToTelegram
{
    use DescribesViewingForTelegram;

    public function __construct(public readonly Viewing $viewing) {}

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
            ->title(__('gshome.crm.reminders.outcome', [
                'time' => $at->format('H:i'),
                'date' => $at->format('d.m.Y'),
                'listing' => $this->viewing->deal->pin->listing_id,
            ], $locale))
            ->warning()
            ->getDatabaseMessage();
    }

    /** Итог уже внесён или сделка закрыта — просьба (в том числе отложенная в очереди) с кнопками зря не уходит. */
    public function toTelegram(User $notifiable): ?OutgoingMessage
    {
        $viewing = self::openViewing($this->viewing->id);
        if ($viewing === null || $viewing->outcome !== null) {
            return null;
        }

        $locale = $notifiable->locale->value;
        $text = __('telegram.personal.outcome_request', [
            'listing' => $this->listingLabel($viewing),
        ] + $this->when($viewing->scheduled_at), $locale);

        $keyboard = array_map(fn (ViewingOutcome $outcome): array => [[
            'text' => __('gshome.crm.viewing_outcome.'.$outcome->value, [], $locale),
            'callback_data' => 'vo:'.$viewing->id.':'.$outcome->value,
        ]], ViewingOutcome::cases());

        return new OutgoingMessage($text."\n".$this->dealLink($viewing, $notifiable), $keyboard);
    }

    /** @param  array<string, mixed>  $payload */
    public static function fromTelegramPayload(array $payload): ?static
    {
        $viewing = self::openViewing($payload['viewing_id'] ?? null);

        return $viewing === null || $viewing->outcome !== null ? null : new self($viewing);
    }

    /** @return array<string, mixed> */
    public function telegramPayload(): array
    {
        return ['viewing_id' => $this->viewing->id];
    }
}
