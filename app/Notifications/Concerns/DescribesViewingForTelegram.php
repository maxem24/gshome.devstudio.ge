<?php

namespace App\Notifications\Concerns;

use App\Filament\Resources\Deals\DealResource;
use App\Models\User;
use App\Models\Viewing;
use Carbon\CarbonInterface;

/** Строки личных Telegram-сообщений про показ: объект, время, ссылка на сделку. Имени и телефона клиента здесь нет по построению. */
trait DescribesViewingForTelegram
{
    /** Показ жив и сделка открыта; иначе сообщение уже никому не нужно. */
    protected static function openViewing(mixed $id): ?Viewing
    {
        $viewing = Viewing::query()->with('deal.pin.object')->find($id);

        return $viewing !== null && $viewing->deal !== null && $viewing->deal->isOpen() ? $viewing : null;
    }

    protected function listingLabel(Viewing $viewing): string
    {
        $pin = $viewing->deal->pin;
        $title = $pin->object?->title;

        return ($title !== null && $title !== '' ? e($title).' ' : '').'(#'.$pin->listing_id.')';
    }

    /** @return array{date: string, time: string} */
    protected function when(CarbonInterface $at): array
    {
        $local = $at->copy()->timezone(config('crm.timezone'));

        return ['date' => $local->format('d.m.Y'), 'time' => $local->format('H:i')];
    }

    protected function dealLink(Viewing $viewing, User $notifiable): string
    {
        $url = DealResource::getUrl('view', ['record' => $viewing->deal]);

        return '<a href="'.e($url).'">'.e(__('telegram.personal.open_deal', [], $notifiable->locale->value)).'</a>';
    }
}
