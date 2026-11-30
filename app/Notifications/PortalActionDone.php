<?php

namespace App\Notifications;

use App\Filament\Pages\ListingView;
use App\Models\PortalPublication;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Notifications\Notification as BaseNotification;

/** Итог действия на портале (черновик, публикация, чтение, отправка, удаление черновика). Колокольчик Filament. */
class PortalActionDone extends BaseNotification
{
    /** @param  ?string  $error  null — успех; иначе текст для агента (без секретов: тексты исключений порталов их не содержат) */
    public function __construct(
        public readonly int $publicationId,
        public readonly string $action,
        public readonly ?string $error,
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
        $publication = PortalPublication::query()->withTrashed()->with('pin')->find($this->publicationId);
        $portal = $publication === null ? '' : __('gshome.portals.name.'.$publication->portal->value, [], $locale);

        $notification = $this->error === null
            ? Notification::make()->success()->title(__('gshome.portals.action.done.'.$this->action, ['portal' => $portal], $locale))
            : Notification::make()->danger()->title(__('gshome.portals.action.failed.'.$this->action, ['portal' => $portal], $locale))->body($this->error);

        $listingId = $publication?->pin?->listing_id;
        if ($listingId !== null) {
            $notification->actions([
                Action::make('open')->label(__('gshome.portals.action.open', [], $locale))->url(ListingView::getUrl(['listing' => $listingId])),
            ]);
        }

        return $notification->getDatabaseMessage();
    }
}
