<?php

namespace App\Notifications;

use App\Models\User;
use App\Models\Viewing;
use App\Notifications\Channels\TelegramChannel;
use App\Notifications\Concerns\DescribesViewingForTelegram;
use App\Telegram\Contracts\ToTelegram;
use App\Telegram\OutgoingMessage;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Filament\Notifications\Notification;
use Illuminate\Notifications\Notification as BaseNotification;

/** Назначен или перенесён показ (`$from` ≠ null — перенос). Без имени и телефона клиента. */
final class ViewingScheduled extends BaseNotification implements ToTelegram
{
    use DescribesViewingForTelegram;

    public function __construct(public readonly Viewing $viewing, public readonly ?CarbonInterface $from = null) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return $notifiable instanceof User && $notifiable->canReceiveTelegram() ? ['database', TelegramChannel::class] : ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(User $notifiable): array
    {
        $locale = $notifiable->locale->value;

        return Notification::make()
            ->title(__($this->from === null ? 'gshome.crm.reminders.scheduled' : 'gshome.crm.reminders.rescheduled', [
                'listing' => $this->viewing->deal->pin->listing_id,
            ] + $this->when($this->viewing->scheduled_at), $locale))
            ->getDatabaseMessage();
    }

    public function toTelegram(User $notifiable): ?OutgoingMessage
    {
        $viewing = self::openViewing($this->viewing->id);
        if ($viewing === null) {
            return null;
        }

        $params = ['listing' => $this->listingLabel($viewing)] + $this->when($viewing->scheduled_at);
        if ($this->from !== null) {
            $params['from'] = implode(' ', $this->when($this->from));
        }
        $text = __($this->from === null ? 'telegram.personal.scheduled' : 'telegram.personal.rescheduled', $params, $notifiable->locale->value);

        return new OutgoingMessage($text."\n".$this->dealLink($viewing, $notifiable));
    }

    /** @param  array<string, mixed>  $payload */
    public static function fromTelegramPayload(array $payload): ?static
    {
        $viewing = self::openViewing($payload['viewing_id'] ?? null);
        if ($viewing === null) {
            return null;
        }
        $from = isset($payload['from']) && is_string($payload['from']) ? Carbon::parse($payload['from']) : null;

        return new self($viewing, $from);
    }

    /** @return array<string, mixed> */
    public function telegramPayload(): array
    {
        return ['viewing_id' => $this->viewing->id, 'from' => $this->from?->toIso8601String()];
    }
}
