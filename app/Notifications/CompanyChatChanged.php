<?php

namespace App\Notifications;

use App\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Notifications\Notification as BaseNotification;

/** Владельцам компании: общий чат привязан, отвязан или бот выпал из группы. Формат — база Filament. */
class CompanyChatChanged extends BaseNotification
{
    public const LINKED = 'linked';

    public const UNLINKED = 'unlinked';

    public const GONE = 'gone';

    public function __construct(
        public readonly string $companyName,
        public readonly string $event,
        public readonly ?string $chatTitle,
        public readonly ?string $byName,
    ) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(User $notifiable): array
    {
        $locale = $notifiable->locale->value;
        $params = [
            'company' => $this->companyName,
            'chat' => $this->chatTitle ?? '—',
            'by' => $this->byName ?? '—',
        ];

        $notification = Notification::make()->title(__("gshome.telegram.chat_{$this->event}_title", $params, $locale));
        if ($this->event !== self::GONE && $this->byName !== null) {
            $notification->body(__("gshome.telegram.chat_{$this->event}_body", $params, $locale));
        }

        return $notification->getDatabaseMessage();
    }
}
