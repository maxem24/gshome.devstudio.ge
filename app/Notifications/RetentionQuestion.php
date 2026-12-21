<?php

namespace App\Notifications;

use App\Filament\Pages\ListingView;
use App\Filament\Pages\RetentionPage;
use App\Filament\Resources\Clients\ClientResource;
use App\Models\ListingPin;
use App\Models\RetentionCheck;
use App\Models\User;
use App\Notifications\Channels\TelegramChannel;
use App\Retention\RetentionChecks;
use App\Retention\SiteState;
use App\Telegram\Contracts\ToTelegram;
use App\Telegram\OutgoingMessage;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Notifications\Notification as BaseNotification;

/** Вопрос о сроке хранения. Имени и телефона клиента в тексте нет — только номер и ссылка. */
final class RetentionQuestion extends BaseNotification implements ToTelegram
{
    public const ASK = 'ask';

    public const REMIND = 'remind';

    /** «Есть ещё вопросы» вместо шестого и следующих за день: без кнопок, ссылка на «Проверку». */
    public const MORE = 'more';

    public function __construct(public readonly RetentionCheck $check, public readonly string $kind = self::ASK) {}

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
            ->warning()
            ->actions([Action::make('open')->label($this->linkLabel($locale))->url($this->url())])
            ->getDatabaseMessage();
    }

    /** Ответ уже дан или запись закрыли — отложенное в очереди сообщение не уходит. */
    public function toTelegram(User $notifiable): ?OutgoingMessage
    {
        $check = $this->check->fresh();
        if ($check === null || ! in_array($check->status, [RetentionCheck::WAITING, RetentionCheck::EXPIRED], true) || $check->record() === null) {
            return null;
        }
        $locale = $notifiable->locale->value;

        return new OutgoingMessage(
            e($this->text($locale))."\n".'<a href="'.e($this->url()).'">'.e($this->linkLabel($locale)).'</a>',
            $this->kind === self::MORE ? [] : self::keyboard($check, $notifiable),
        );
    }

    /** @return list<list<array<string, mixed>>> */
    public static function keyboard(RetentionCheck $check, User $user): array
    {
        $checks = app(RetentionChecks::class);
        $rows = [];
        foreach (self::answersFor($check) as $answer => $label) {
            if ($answer !== RetentionChecks::SNOOZE || $checks->canSnooze($check, $user)) {
                $rows[] = [['text' => __($label, [], $user->locale->value), 'callback_data' => "rt:{$check->id}:{$answer}"]];
            }
        }

        return $rows;
    }

    /**
     * Ответы и подписи к ним. У клиента без метки вместо «ещё ищет» — выбор метки: её вправе поставить каждый, кого спросили.
     *
     * @return array<string, string> ответ ⇒ ключ подписи
     */
    public static function answersFor(RetentionCheck $check): array
    {
        $who = $check->subject_type === RetentionCheck::PIN ? 'object' : 'client';

        $still = $check->needs_tag
            ? array_combine(RetentionChecks::TAGS, array_map(fn (string $tag): string => 'gshome.crm.client_tag.'.$tag, RetentionChecks::TAGS))
            : [RetentionChecks::STILL => 'retention.answers.still_'.$who];

        return $still + [
            RetentionChecks::SNOOZE => 'retention.answers.snooze',
            RetentionChecks::GONE => 'retention.answers.gone_'.$who,
        ];
    }

    public function text(string $locale): string
    {
        if ($this->kind === self::MORE) {
            return __('retention.question.more', [], $locale);
        }
        $check = $this->check;
        $parts = $this->kind === self::REMIND ? [__('retention.question.remind', [], $locale)] : [];
        if ($check->subject_type === RetentionCheck::PIN) {
            $object = $this->pin()?->object;
            $parts[] = __('retention.question.'.($check->site_state === SiteState::Removed ? 'removed' : 'active'), [
                'title' => $object->title ?? '№'.$object?->listing_id,
                // У старых объектов площадка не записана — не выдумываем.
                'site' => __('retention.sites.'.match ($object?->source) {
                    null, '' => 'unknown',
                    'myhome_ge' => 'myhome',
                    default => 'ss',
                }, [], $locale),
            ], $locale);
            if (in_array('publication', $check->protections, true)) {
                $parts[] = __('retention.question.publication', [], $locale);
            }
        } else {
            $parts[] = __('retention.question.'.($check->needs_tag ? 'client_tag' : 'client'), ['id' => $check->subject_id], $locale);
        }
        if ($check->status !== RetentionCheck::WAITING) {
            return implode(' ', $parts); // срок ответа уже прошёл
        }
        $parts[] = __('retention.question.answer_by', ['date' => $check->answer_by->copy()->timezone(config('crm.timezone'))->format('d.m.Y')], $locale);

        return implode(' ', $parts);
    }

    private function pin(): ?ListingPin
    {
        return ListingPin::withTrashed()->with('object')->find($this->check->subject_id);
    }

    private function url(): string
    {
        if ($this->kind === self::MORE) {
            return RetentionPage::getUrl();
        }

        return $this->check->subject_type === RetentionCheck::PIN
            ? ListingView::getUrl(['listing' => (int) $this->pin()?->listing_id])
            : ClientResource::getUrl('view', ['record' => $this->check->subject_id]);
    }

    private function linkLabel(string $locale): string
    {
        return __('retention.open_'.($this->kind === self::MORE ? 'page' : ($this->check->subject_type === RetentionCheck::PIN ? 'object' : 'client')), [], $locale);
    }

    /** @param  array<string, mixed>  $payload */
    public static function fromTelegramPayload(array $payload): ?static
    {
        $check = RetentionCheck::query()->find($payload['check_id'] ?? null);

        return $check === null ? null : new self($check, in_array($payload['kind'] ?? null, [self::REMIND, self::MORE], true) ? $payload['kind'] : self::ASK);
    }

    /** @return array<string, mixed> */
    public function telegramPayload(): array
    {
        return ['check_id' => $this->check->id, 'kind' => $this->kind];
    }
}
