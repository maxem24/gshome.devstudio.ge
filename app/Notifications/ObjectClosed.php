<?php

namespace App\Notifications;

use App\Crm\Pins;
use App\Filament\Pages\ListingView;
use App\Models\ListingObject;
use App\Models\User;
use App\Notifications\Channels\TelegramChannel;
use App\Telegram\Contracts\ToTelegram;
use App\Telegram\OutgoingMessage;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Notifications\Notification as BaseNotification;

/** Объект закрыт другим агентом. Формат — база Filament, чтобы лежало в колокольчике. */
final class ObjectClosed extends BaseNotification implements ToTelegram
{
    /** @param  ?User  $closer  закрывший; имя берётся при показе и только если смотрящему его можно знать */
    public function __construct(
        public readonly ListingObject $object,
        public readonly string $reason,
        public readonly ?User $closer,
    ) {}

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
            ->title($this->text($notifiable, $locale))
            ->actions([
                Action::make('open')
                    ->label(__('gshome.crm.objects.open', [], $locale))
                    ->url(ListingView::getUrl(['listing' => $this->object->listing_id])),
            ])
            ->getDatabaseMessage();
    }

    private function text(User $viewer, string $locale): string
    {
        $name = $this->closer === null ? null : app(Pins::class)->nameFor($this->closer, $viewer);
        $params = [
            'title' => $this->object->title ?? '№'.$this->object->listing_id,
            'name' => $name,
        ];

        // won: без имени — «другой компании»; остальные причины — отдельный ключ без имени.
        $key = match ($this->reason) {
            'won' => $name === null ? 'closed_by_other_company' : 'closed_by',
            'fake' => $name === null ? 'closed_fake_anon' : 'closed_fake',
            default => $name === null ? 'closed_rented_elsewhere_anon' : 'closed_rented_elsewhere',
        };

        return __('gshome.crm.objects.'.$key, $params, $locale);
    }

    public function toTelegram(User $notifiable): OutgoingMessage
    {
        $locale = $notifiable->locale->value;
        $url = ListingView::getUrl(['listing' => $this->object->listing_id]);

        return new OutgoingMessage(
            e($this->text($notifiable, $locale))."\n".'<a href="'.e($url).'">'.e(__('gshome.crm.objects.open', [], $locale)).'</a>',
        );
    }

    /** @param  array<string, mixed>  $payload */
    public static function fromTelegramPayload(array $payload): ?static
    {
        $object = ListingObject::query()->find($payload['object_id'] ?? null);

        return $object === null || ! is_string($payload['reason'] ?? null)
            ? null
            : new self($object, $payload['reason'], User::query()->find($payload['closer_id'] ?? null));
    }

    /** @return array<string, mixed> */
    public function telegramPayload(): array
    {
        return ['object_id' => $this->object->id, 'reason' => $this->reason, 'closer_id' => $this->closer?->id];
    }
}
