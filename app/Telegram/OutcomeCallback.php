<?php

namespace App\Telegram;

use App\Crm\Deals;
use App\Crm\Exceptions\CrmForbidden;
use App\Crm\Exceptions\DealClosed;
use App\Crm\Viewings;
use App\Enums\ViewingOutcome;
use App\Filament\Resources\Deals\DealResource;
use App\Models\User;
use App\Models\Viewing;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Кнопка итога показа в личном сообщении: callback_data `vo:{viewing_id}:{outcome}`.
 * Кнопка не защита: пользователь берётся по from.id, права и запись идут через Viewings::recordOutcome,
 * как в панели. Запрет «итог уже внесён» живёт только здесь, в панели итог по-прежнему можно исправить.
 */
class OutcomeCallback
{
    public function __construct(
        private readonly TelegramClient $client,
        private readonly Viewings $viewings,
        private readonly Deals $deals,
    ) {}

    /** @param  array<string, mixed>  $callbackQuery */
    public function handle(array $callbackQuery): void
    {
        $id = $callbackQuery['id'] ?? null;
        if (! is_string($id) || $id === '') {
            return;
        }

        $data = $callbackQuery['data'] ?? null;
        if (! is_string($data) || ! preg_match('~^vo:(\d+):([a-z_]+)$~', $data, $m)
            || ($outcome = ViewingOutcome::tryFrom($m[2])) === null
            || ($viewing = Viewing::query()->with('deal')->find((int) $m[1])) === null
            || $viewing->deal === null) {
            $this->answer($id, __('telegram.unknown'));

            return;
        }

        $fromId = $callbackQuery['from']['id'] ?? null;
        $user = is_int($fromId) ? User::query()->where('telegram_chat_id', $fromId)->first() : null;
        if ($user === null || ! $user->canReceiveTelegram()) {
            $this->answer($id, __('telegram.outcome.not_linked'));

            return;
        }

        $locale = $user->locale->value;

        try {
            $existing = $this->record($viewing, $outcome, $user);
        } catch (DealClosed) {
            $this->answer($id, __('telegram.outcome.deal_closed', [], $locale), true);

            return;
        } catch (CrmForbidden) {
            $this->answer($id, __('telegram.outcome.forbidden', [], $locale), true);

            return;
        }

        $label = __('gshome.crm.viewing_outcome.'.($existing ?? $outcome)->value, [], $locale);
        $this->answer($id, __('telegram.outcome.'.($existing === null ? 'saved' : 'already'), ['outcome' => $label], $locale));
        $this->edit($callbackQuery, $viewing, $existing ?? $outcome, $label, $locale, $existing === null);
    }

    /**
     * Порядок блокировок общий с панелью: объект, сделка (lockOpen), затем показ.
     *
     * @return ViewingOutcome|null уже внесённый итог (тогда ничего не записано) или null, если записали
     */
    private function record(Viewing $viewing, ViewingOutcome $outcome, User $user): ?ViewingOutcome
    {
        return DB::transaction(function () use ($viewing, $outcome, $user): ?ViewingOutcome {
            $this->deals->lockOpen($viewing->deal, $user);

            $locked = Viewing::query()->whereKey($viewing->getKey())->lockForUpdate()->firstOrFail();
            if ($locked->outcome !== null) {
                return $locked->outcome;
            }

            $this->viewings->recordOutcome($locked, $outcome, $user);

            return null;
        });
    }

    /** @param  array<string, mixed>  $callback */
    private function edit(array $callback, Viewing $viewing, ViewingOutcome $outcome, string $label, string $locale, bool $saved): void
    {
        $message = $callback['message'] ?? null;
        $chatId = is_array($message) && is_array($message['chat'] ?? null) ? ($message['chat']['id'] ?? null) : null;
        $messageId = is_array($message) ? ($message['message_id'] ?? null) : null;
        if (! is_int($chatId) || ! is_int($messageId)) {
            return;
        }

        try {
            $pin = $viewing->deal->pin;
            $title = $pin->object?->title;
            $listing = ($title !== null && $title !== '' ? e($title).' ' : '').'(#'.$pin->listing_id.')';
            $html = __('telegram.outcome.edited', ['listing' => $listing, 'outcome' => e($label)], $locale);
            if ($saved && $outcome === ViewingOutcome::AnotherMeeting) {
                $url = DealResource::getUrl('view', ['record' => $viewing->deal]);
                $html .= "\n".'<a href="'.e($url).'">'.e(__('telegram.outcome.assign', [], $locale)).'</a>';
            }
            $this->client->editMessageText($chatId, $messageId, new OutgoingMessage($html));
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function answer(string $id, string $text, bool $alert = false): void
    {
        try {
            $this->client->answerCallbackQuery($id, $text, $alert);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
