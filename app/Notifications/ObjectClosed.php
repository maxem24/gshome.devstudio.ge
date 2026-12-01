<?php

namespace App\Notifications;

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
    /** @param  ?string  $name  имя закрывшего; null — смотрящему его видеть нельзя */
    public function __construct(
        public readonly ListingObject $object,
        public readonly string $reason,
        public readonly ?string $name,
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
            ->title($this->text($locale))
            ->actions([
                Action::make('open')
                    ->label(__('gshome.crm.objects.open', [], $locale))
                    ->url(ListingView::getUrl(['listing' => $this->object->listing_id])),
            ])
            ->getDatabaseMessage();
    }

    private function text(string $locale): string
    {
        $params = [
            'title' => $this->object->title ?? '№'.$this->object->listing_id,
            'name' => $this->name,
        ];

        // won: без имени — «другой компании»; остальные причины — отдельный ключ без имени.
        $key = match ($this->reason) {
            'won' => $this->name === null ? 'closed_by_other_company' : 'closed_by',
            'fake' => $this->name === null ? 'closed_fake_anon' : 'closed_fake',
            default => $this->name === null ? 'closed_rented_elsewhere_anon' : 'closed_rented_elsewhere',
        };

        return __('gshome.crm.objects.'.$key, $params, $locale);
    }

    public function toTelegram(User $notifiable): OutgoingMessage
    {
        $locale = $notifiable->locale->value;
        $url = ListingView::getUrl(['listing' => $this->object->listing_id]);

        return new OutgoingMessage(
            e($this->text($locale))."\n".'<a href="'.e($url).'">'.e(__('gshome.crm.objects.open', [], $locale)).'</a>',
        );
    }

    /** @param  array<string, mixed>  $payload */
    public static function fromTelegramPayload(array $payload): ?static
    {
        $object = ListingObject::query()->find($payload['object_id'] ?? null);

        return $object === null || ! is_string($payload['reason'] ?? null)
            ? null
            : new self($object, $payload['reason'], is_string($payload['name'] ?? null) ? $payload['name'] : null);
    }

    /** Имя закрывшего — имя коллеги, не телефон; без него текст не собрать. @return array<string, mixed> */
    public function telegramPayload(): array
    {
        return ['object_id' => $this->object->id, 'reason' => $this->reason, 'name' => $this->name];
    }
}
