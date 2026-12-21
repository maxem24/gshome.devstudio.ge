<?php

namespace App\Notifications;

use App\Filament\Pages\ListingView;
use App\Jobs\PortalAction;
use App\Models\PortalPublication;
use App\Models\User;
use App\Portals\PortalError;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Notifications\Notification as BaseNotification;

/**
 * Итог действия на портале (черновик, публикация, чтение, отправка, удаление черновика). Колокольчик Filament.
 * Причина отказа — в теле, на языке получателя (код отказа из строки, PortalError). Публикация упёрлась в деньги
 * (ss.ge: лимит исчерпан; MyHome: не оплачено) — свой заголовок, текст и ссылка в кабинет портала.
 */
class PortalActionDone extends BaseNotification
{
    /**
     * @param  ?string  $error  null — успех; иначе текст для агента по-русски (без секретов: тексты исключений порталов их не содержат)
     * @param  ?array<string, mixed>  $errorCode  код известного отказа (error_code строки): текст на языке получателя
     */
    public function __construct(
        public readonly int $publicationId,
        public readonly string $action,
        public readonly ?string $error,
        public readonly ?array $errorCode = null,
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
        $reason = PortalError::display($this->errorCode, $this->error, $locale);

        $listingId = $publication?->pin?->listing_id;
        $money = $publication !== null && in_array($this->action, [PortalAction::PUBLISH, PortalAction::PAY], true) ? $this->noMoney($publication) : null;
        $published = $this->error === null && $this->action === PortalAction::PUBLISH;
        $ids = $published && $listingId !== null
            ? ($publication?->external_number !== null
                ? __('gshome.portals.action.done.publish_ids_number', ['id' => $listingId, 'number' => $publication->external_number], $locale)
                : __('gshome.portals.action.done.publish_ids', ['id' => $listingId], $locale))
            : null;
        $notification = match (true) {
            $money !== null => Notification::make()->warning()
                ->title(__('gshome.portals.card.money.title', ['portal' => $portal], $locale))
                ->body(__('gshome.portals.card.money.'.$money, ['portal' => $portal], $locale)),
            $published => Notification::make()->success()
                ->title(__('gshome.portals.action.done.publish', ['portal' => $portal], $locale))
                ->body($ids),
            $this->error === null => Notification::make()->success()->title(__('gshome.portals.action.done.'.$this->action, ['portal' => $portal], $locale)),
            default => Notification::make()->danger()->title(__('gshome.portals.action.failed.'.$this->action, ['portal' => $portal], $locale))->body($reason),
        };

        $actions = [];
        if ($listingId !== null) {
            $actions[] = Action::make('open')->label(__('gshome.portals.action.open', [], $locale))->url(ListingView::getUrl(['listing' => $listingId]));
        }
        if ($money !== null && $publication !== null) {
            $actions[] = Action::make('cabinet')->label(__('gshome.portals.card.money.open', ['portal' => $portal], $locale))
                ->url($publication->portal->cabinetUrl(), shouldOpenInNewTab: true);
        }
        if ($actions !== []) {
            $notification->actions($actions);
        }

        return $notification->getDatabaseMessage();
    }

    /**
     * Деньги: отказ ss.ge по лимиту — по коду этого уведомления; «не оплачено» MyHome — успех публикации, у которой
     * чтение после неё показало статус unpaid.
     *
     * @return 'limit'|'unpaid'|null
     */
    private function noMoney(PortalPublication $publication): ?string
    {
        if ($this->error !== null) {
            return in_array($this->errorCode['key'] ?? null, PortalError::NO_MONEY_KEYS, true) ? 'limit' : null;
        }

        return PortalError::noMoney($publication) === 'unpaid' ? 'unpaid' : null;
    }
}
