<?php

namespace App\Filament\Pages\Concerns;

use App\Crm\Exceptions\CrmForbidden;
use App\Crm\Pins;
use App\Filament\Forms\CooperationFields;
use App\Filament\Pages\MyPortals;
use App\Jobs\PortalAction;
use App\Models\PortalPublication;
use App\Models\User;
use App\Portals\CollectorBindings;
use App\Portals\DraftBuilder;
use App\Portals\Exceptions\AlreadyPublished;
use App\Portals\Exceptions\PortalRejected;
use App\Portals\Exceptions\PortalSlotBusy;
use App\Portals\ListingDraft;
use App\Portals\PhoneScrubber;
use App\Portals\Portal;
use App\Portals\PortalAccounts;
use App\Portals\PortalDiff;
use App\Portals\PortalError;
use App\Portals\PortalTables;
use App\Portals\Publications;
use App\Portals\PublicationStatus;
use App\Portals\PublishRequirements;
use App\RealEstate\Collector\CollectorApiException;
use App\RealEstate\Exceptions\RealEstateException;
use App\RealEstate\RealEstateClient;
use App\Sheets\ListingSheet;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Image;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Livewire\Attributes\Locked;

/**
 * Секция «Порталы» карточки объекта: по карточке на MyHome и ss.ge, действия вызывают App\Portals\Publications.
 * Права и учётки проверяет сервис; здесь — только показ, окно правки и перевод отказов в уведомления.
 * Нужны на странице: pin(): ?ListingPin, viewer(): User, currentListing(): ?Listing.
 */
trait ManagesPortalPublications
{
    /** Портал ⇒ отмеченные поля «Принять с портала». Не Locked: чекбоксы пишут сюда с клиента, список проверяет сервис. */
    public array $acceptFields = [];

    /**
     * Строка ⇒ «нет денег» (limit | unpaid), которое окно уже показало или которое было до открытия страницы:
     * окно открывается один раз на итог, а не на каждом опросе. Публикация (publish/collect) снимает отметку.
     *
     * @var array<int, string>
     */
    #[Locked]
    public array $portalMoneySeen = [];

    /** Итоги «нет денег», которые уже были до открытия страницы, окно не показывает: оно — про свежий итог. */
    public function mountManagesPortalPublications(): void
    {
        foreach ($this->portalRows() as $row) {
            $kind = PortalError::noMoney($row);
            if ($kind !== null) {
                $this->portalMoneySeen[$row->id] = $kind;
            }
        }
    }

    /** @return Collection<int, PortalPublication> строки пина, новые первыми */
    private function portalRows(): Collection
    {
        $pin = $this->pin();
        if ($pin === null || ! $this->portalsVisible()) {
            return new Collection;
        }

        return PortalPublication::query()->where('listing_pin_id', $pin->id)->orderByDesc('id')->get();
    }

    /**
     * Опрос секции (wire:poll, пока идёт задание). Публикация закончилась «нет денег» (ss.ge: лимит исчерпан;
     * MyHome: не оплачено) — окно с текстом и ссылкой в кабинет портала, один раз на итог.
     */
    public function portalPoll(): void
    {
        // Открыто другое окно (черновик, подтверждение): не перебиваем, покажем на следующем опросе.
        if (($this->mountedActions ?? []) !== []) {
            return;
        }
        foreach ($this->portalRows() as $row) {
            if (in_array($row->action, [PortalAction::PUBLISH, PortalAction::COLLECT], true)) {
                unset($this->portalMoneySeen[$row->id]); // новый итог публикации — окно снова можно показать

                continue;
            }
            $kind = PortalError::noMoney($row);
            if ($kind === null || ($this->portalMoneySeen[$row->id] ?? null) === $kind) {
                continue;
            }
            $this->portalMoneySeen[$row->id] = $kind;
            $this->mountAction('portalNoMoney', ['portal' => $row->portal->value, 'kind' => $kind]);

            return;
        }
    }

    /** Видна ли секция: объект в работе у смотрящего или он вправе его вести. */
    public function portalsVisible(): bool
    {
        $pin = $this->pin();

        return $pin !== null && app(Pins::class)->canManage($pin, $this->viewer());
    }

    /** Идёт ли хоть одно задание: пока идёт, секция опрашивает сервер (wire:poll.5s). */
    public function portalsBusy(): bool
    {
        $pin = $this->pin();

        return $pin !== null && PortalPublication::query()->where('listing_pin_id', $pin->id)->whereNotNull('action')->get()
            ->contains(fn (PortalPublication $row): bool => $row->isBusy());
    }

    /**
     * Объявление снято на сайте: это показала актуализация на странице или сбор перед публикацией (его ведёт
     * очередь, признак — в ошибке строки). Старая ошибка не запирает объявление, которое снова открывается.
     */
    public function portalListingRemoved(): bool
    {
        if ($this->refresh['removed'] ?? false) {
            return true;
        }
        if (! $this->portalRows()->contains(fn (PortalPublication $row): bool => in_array($row->error_code['key'] ?? null, PortalError::REMOVED_KEYS, true))) {
            return false;
        }
        try {
            return app(RealEstateClient::class)->listing((int) ($this->card['id'] ?? 0)) === null;
        } catch (RealEstateException) {
            return false;
        }
    }

    /** @throws PortalRejected */
    private function portalAssertNotRemoved(): void
    {
        if ($this->portalListingRemoved()) {
            throw PortalRejected::because('gshome.portals.card.listing_removed');
        }
    }

    /** Почему объект этого типа на портал не отправляем (участок, коммерция без кодов); null — отправляем. */
    private function portalClosedText(Portal $portal): ?string
    {
        $key = rescue(fn (): ?string => PublishRequirements::closed($portal, (string) ($this->card['property_type_slug'] ?? '')), null, report: false);

        return $key === null ? null : __($key, ['portal' => $portal->label()]);
    }

    /**
     * Карточки для blade: по одной на портал.
     *
     * @return list<array<string, mixed>>
     */
    public function portalCards(): array
    {
        $pin = $this->pin();
        if ($pin === null || ! $this->portalsVisible()) {
            return [];
        }

        $rows = $this->portalRows()->groupBy(fn (PortalPublication $row): string => $row->portal->value);

        $removed = $this->portalListingRemoved();

        return array_map(function (Portal $portal) use ($rows, $removed): array {
            $card = $this->portalCard($portal, $rows->get($portal->value) ?? new Collection);
            $closed = $this->portalClosedText($portal);
            if ($removed || $closed !== null) {
                // Отправлять нечего или нельзя: рабочих кнопок отправки нет, остальное (снять, подтянуть) — как было.
                $card['can'] = ['saveDraft' => false, 'publish' => false, 'publishNew' => false, 'fillAndPublish' => false] + $card['can'];
                $card['blocked'] ??= $removed ? null : $closed;
            }

            return $card;
        }, Portal::cases());
    }

    /**
     * Шкала хода публикации (решение 21.12): информация → фото → объявление → оплата (MyHome) → опубликовано.
     * Видна, пока идёт публикация или сбор, и после ошибки — с красным шагом, на котором упало. Опубликовано —
     * шкалы нет, остаются плашки статуса.
     *
     * @return list<array{key: string, label: string, state: string}> state: done, current, failed, todo
     */
    private function portalSteps(PortalPublication $row, bool $busy): array
    {
        $running = $busy && in_array($row->action, [PortalAction::PUBLISH, PortalAction::COLLECT], true);
        $failed = ! $busy && $row->status === PublicationStatus::Failed;
        if ($row->stage === null || (! $running && ! $failed)) {
            return [];
        }

        $keys = ['info', 'photos', 'create'];
        if ($row->portal === Portal::MyHome) {
            $keys[] = 'pay';
        }
        $keys[] = 'done';
        $at = match ($row->stage) {
            PortalPublication::STAGE_COLLECT => 'info',
            PortalPublication::STAGE_QUEUED, PortalPublication::STAGE_PHOTOS => 'photos',
            PortalPublication::STAGE_CREATE => 'create',
            PortalPublication::STAGE_PAY => 'pay',
            default => 'photos',
        };
        $position = (int) array_search($at, $keys, true);

        $steps = [];
        foreach ($keys as $n => $key) {
            $state = match (true) {
                $n < $position => 'done',
                $n === $position => $failed ? 'failed' : 'current',
                default => 'todo',
            };
            $label = $key === 'photos' && $row->stage === PortalPublication::STAGE_QUEUED && $state === 'current'
                ? __('gshome.portals.card.steps.queued') : __('gshome.portals.card.steps.'.$key);
            $steps[] = ['key' => $key, 'label' => $label, 'state' => $state];
        }

        return $steps;
    }

    /**
     * @param  Collection<int, PortalPublication>  $rows  строки портала, новые первыми
     * @return array<string, mixed>
     */
    private function portalCard(Portal $portal, Collection $rows): array
    {
        $viewer = $this->viewer();
        $service = app(Publications::class);
        $live = $rows->first(fn (PortalPublication $row): bool => $row->status->isActive());
        $row = $live ?? $rows->first();

        $card = [
            'key' => $portal->value, 'name' => __('gshome.portals.name.'.$portal->value), 'row' => $row, 'link' => MyPortals::getUrl(),
            'connect' => false, 'blocked' => null, 'chips' => [], 'synced' => null, 'error' => null, 'collecting' => false, 'steps' => [],
            'diff' => [], 'acceptable' => false, 'oursChanged' => false, 'sheet' => null, 'collector' => null,
            'can' => ['sheetRetry' => false, 'saveDraft' => false, 'publish' => false, 'publishNew' => false, 'fillAndPublish' => false, 'edit' => false, 'pull' => false, 'push' => false, 'pay' => false, 'discard' => false, 'dismiss' => false],
        ];

        $busy = $row?->isBusy() ?? false;
        $blocked = null;
        $mayUse = false; // вправе пользоваться учёткой строки (её состояние — отдельно, в $blocked)
        if ($row !== null && ($live !== null || $row->status === PublicationStatus::Failed)) {
            try {
                $service->authorizeAccountUse($row, $viewer);
                $mayUse = true;
                $service->accountOf($row, false);
            } catch (PortalRejected $e) {
                $blocked = $e->userMessage();
            }
        }
        $card['blocked'] = $live !== null ? $blocked : null;

        if ($row !== null) {
            $card['chips'] = $this->portalChips($row);
            $card['error'] = $busy ? null : PortalError::ofRow($row);
            $card['collecting'] = $busy && $row->action === PortalAction::COLLECT;
            $card['steps'] = $this->portalSteps($row, $busy);
            $card['synced'] = $row->synced_at?->timezone(config('app.timezone'))->format('d.m H:i');
        }

        if ($live === null) {
            // Живой строки нет (нет, снята, ошибка): «Опубликовать» одним нажатием — окно, черновик, публикация;
            // «Сохранить в черновик» — второстепенно. Обе — с учётки нажавшего, как новый черновик.
            $card['blocked'] = null;
            if ($busy) {
                return $card;
            }
            if (app(PortalAccounts::class)->current($viewer, $portal) === null) {
                $card['connect'] = true;
            } elseif (app(PortalAccounts::class)->agentPhone($viewer) === null) {
                // Портал без номера не примет: говорим сразу, а не после заполнения окна.
                $card['blocked'] = __('gshome.portals.start.no_phone');
            } else {
                $card['can']['saveDraft'] = $portal !== Portal::SsGe; // ss.ge — только одним нажатием (решение 17.12)
                $card['can']['publishNew'] = true;
                $card['collector'] = $this->portalCollectorHint($portal, $viewer);
            }

            return $card;
        }

        if ($busy) {
            return $card;
        }
        if ($blocked !== null) {
            // «На портале его нет — снять» портал не трогает: доступно и при стёртой или сменённой учётке.
            $card['can']['dismiss'] = $mayUse && $live->status === PublicationStatus::Unknown;

            return $card;
        }

        $status = $live->status;
        $card['diff'] = $this->portalDiffLines($live);
        $card['acceptable'] = in_array($status, [PublicationStatus::Draft, PublicationStatus::Published, PublicationStatus::Unknown], true)
            && collect($card['diff'])->contains('acceptable', true);
        $card['oursChanged'] = $status === PublicationStatus::Published && $live->ours_changed_at !== null;
        // Google-таблица компании (спека 09.12): записано / не записалось и ручной повтор.
        if ($status === PublicationStatus::Published) {
            $card['sheet'] = $live->sheet_row_at !== null ? 'written' : ($live->sheet_error !== null ? 'failed' : null);
        }

        $canPublish = in_array($status, [PublicationStatus::Queued, PublicationStatus::Draft], true);
        // Ручной ввод недостающих полей правит нашу копию (editOurs), а это можно только у черновика.
        $missing = $status === PublicationStatus::Draft && $live->payload !== []
            ? (rescue(fn (): array => PublishRequirements::missing($portal, ListingDraft::fromArray($live->payload)), [], report: false) ?? [])
            : [];
        if ($canPublish) {
            // Публикует программа владельца учётки строки (тимлид может жать за агента), а не смотрящего.
            $owner = data_get($live, 'account.user'); // учётку могли стереть
            $card['collector'] = $this->portalCollectorHint($portal, $owner instanceof User ? $owner : $viewer);
        }
        $card['can'] = [
            'saveDraft' => $canPublish && $portal !== Portal::SsGe,
            // «Опубликовать» остаётся и без полей портала: на актуализируемой карточке оно само запускает сбор
            // полной информации (спека 09.12, раздел 2). «Заполнить и опубликовать» — рядом, не вместо.
            'publish' => $canPublish,
            'publishNew' => false,
            'fillAndPublish' => $missing !== [],
            'sheetRetry' => $card['sheet'] === 'failed' && app(ListingSheet::class)->enabledFor($live->user?->company),
            'edit' => in_array($status, [PublicationStatus::Draft, PublicationStatus::Published], true),
            'pull' => in_array($status, [PublicationStatus::Published, PublicationStatus::Unknown], true) && $live->external_id !== null,
            'push' => $status === PublicationStatus::Published && $live->external_id !== null && ($card['diff'] !== [] || $card['oursChanged']),
            'pay' => $portal === Portal::MyHome && $status === PublicationStatus::Published && $live->external_id !== null
                && ($live->portal_state['status'] ?? null) === 'unpaid',
            'discard' => $status === PublicationStatus::Draft,
            'dismiss' => $status === PublicationStatus::Unknown,
        ];

        return $card;
    }

    /** @return list<array{label: string, color: string, url: ?string, copy?: ?string}> */
    private function portalChips(PortalPublication $row): array
    {
        if ($row->isBusy()) {
            return [['label' => __('gshome.portals.card.action.'.$row->action), 'color' => 'info', 'url' => null]];
        }

        // Черновик удалили или исход «неизвестен» сняли, а объявления на портале не было (external_id нет):
        // «Снято на портале» вводило бы в заблуждение — карточка выглядит как до первого черновика.
        if ($row->status === PublicationStatus::Removed && $row->external_id === null) {
            return [];
        }

        $chips = [match ($row->status) {
            PublicationStatus::Draft => ['label' => __('gshome.portals.card.status.draft'), 'color' => 'gray', 'url' => null],
            PublicationStatus::Queued => ['label' => __('gshome.portals.card.status.queued'), 'color' => 'gray', 'url' => null],
            PublicationStatus::Publishing => ['label' => __('gshome.portals.card.status.publishing'), 'color' => 'info', 'url' => null],
            PublicationStatus::Published => [
                'label' => $row->external_number !== null ? __('gshome.portals.card.status.published_number', ['number' => $row->external_number]) : __('gshome.portals.card.status.published'),
                'color' => 'success', 'url' => $this->portalSafeUrl($row->external_url),
                'copy' => $row->external_number,
            ],
            PublicationStatus::Unknown => ['label' => __('gshome.portals.card.status.unknown'), 'color' => 'warning', 'url' => null],
            PublicationStatus::Failed => ['label' => __('gshome.portals.card.status.failed'), 'color' => 'danger', 'url' => null],
            PublicationStatus::Removed => ['label' => __('gshome.portals.card.status.removed'), 'color' => 'gray', 'url' => null],
        }];

        // Статус портала показываем только когда он добавляет сведений: «черновик» из portal_state у опубликованной строки вводил бы в заблуждение.
        $portalStatus = $row->portal_state['status'] ?? null;
        if ($row->status === PublicationStatus::Published && in_array($portalStatus, ['moderation', 'unpaid', 'removed'], true)) {
            $chips[] = ['label' => __('gshome.portals.card.status.'.$portalStatus), 'color' => 'warning', 'url' => null];
        }

        return $chips;
    }

    /** Ссылка из базы идёт в href: только http(s). */
    private function portalSafeUrl(?string $url): ?string
    {
        return $url !== null && preg_match('#^https?://#i', $url) === 1 ? $url : null;
    }

    /** @return list<array{field: string, label: string, ours: string, portal: string, acceptable: bool}> */
    private function portalDiffLines(PortalPublication $row): array
    {
        $lines = [];
        foreach ($row->diff ?? [] as $field => $values) {
            $lines[] = [
                'field' => (string) $field,
                'label' => __('gshome.portals.card.field.'.$field),
                'ours' => $this->portalValue($values['ours'] ?? null),
                'portal' => $this->portalValue($values['portal'] ?? null),
                'acceptable' => $field !== PortalDiff::PHOTO_COUNT,
            ];
        }

        return $lines;
    }

    private function portalValue(mixed $value): string
    {
        return match (true) {
            $value === null || $value === '' => '—',
            is_float($value) => rtrim(rtrim(number_format($value, 2, '.', ' '), '0'), '.'),
            is_scalar($value) => Str::limit((string) $value, 120),
            default => '—',
        };
    }

    // --- Действия ---

    private function portalArgument(array $arguments): Portal
    {
        $portal = Portal::tryFrom((string) ($arguments['portal'] ?? ''));
        abort_if($portal === null, 404);

        return $portal;
    }

    /** Живая строка портала у пина смотрящего; иначе null. */
    private function portalLiveRow(Portal $portal): ?PortalPublication
    {
        $pin = $this->pin();

        return $pin === null ? null : PortalPublication::query()
            ->where('listing_pin_id', $pin->id)->where('portal', $portal->value)
            ->whereIn('status', array_map(fn (PublicationStatus $s): string => $s->value, array_filter(PublicationStatus::cases(), fn (PublicationStatus $s): bool => $s->isActive())))
            ->first();
    }

    private function portalLastRow(Portal $portal): ?PortalPublication
    {
        $pin = $this->pin();

        return $pin === null ? null : ($this->portalLiveRow($portal)
            ?? PortalPublication::query()->where('listing_pin_id', $pin->id)->where('portal', $portal->value)->latest('id')->first());
    }

    /** Отказы сервиса — тексты для человека: показываем их, а не 500. */
    private function portalGuard(Closure $do, ?string $success = null, ?Portal $portal = null): void
    {
        // Публикация сразу на оба портала: отказ называет портал.
        $title = fn (string $text): string => $portal === null ? $text : __('gshome.portals.name.'.$portal->value).': '.$text;
        try {
            $do();
        } catch (PortalSlotBusy) {
            Notification::make()->title($title(__('gshome.portals.action.ssge_slot_busy')))->danger()->send();

            return;
        } catch (AlreadyPublished) {
            Notification::make()->title($title(__('gshome.portals.card.already')))->danger()->send();

            return;
        } catch (PortalRejected $e) {
            Notification::make()->title($title($e->userMessage()))->danger()->send();

            return;
        } catch (CrmForbidden) {
            Notification::make()->title($title(__('gshome.portals.card.forbidden')))->danger()->send();

            return;
        } catch (InvalidArgumentException) {
            Notification::make()->title(__('gshome.portals.card.invalid'))->danger()->send();

            return;
        }

        if ($success !== null) {
            Notification::make()->title($success)->success()->send();
        }
    }

    /** Простая кнопка карточки: одно действие сервиса над живой строкой. */
    /** @param  string|false|null  $success  текст успеха; null — «Принято, выполняем…»; false — его шлёт сам $call */
    private function portalRowAction(string $name, string $label, Heroicon $icon, Closure $call, string $color = 'gray', bool $withFailed = false, string|false|null $success = null): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon($icon)
            ->color($color)
            ->visible(fn (): bool => $this->portalsVisible())
            ->action(function (array $arguments, array $data) use ($call, $withFailed, $success): void {
                $portal = $this->portalArgument($arguments);
                $row = $withFailed ? $this->portalLastRow($portal) : $this->portalLiveRow($portal);
                if ($row === null) {
                    Notification::make()->title(__('gshome.portals.action.not_allowed'))->danger()->send();

                    return;
                }
                $this->portalGuard(fn () => $call($row, app(Publications::class), $this->viewer(), $data), $success === false ? null : ($success ?? __('gshome.portals.card.started')));
            });
    }

    protected function portalSheetRetryAction(): Action
    {
        return $this->portalRowAction('portalSheetRetry', __('gshome.portals.card.button.sheet_retry'), Heroicon::OutlinedTableCells, fn ($row, Publications $s, $user) => $s->retrySheetRow($row, $user));
    }

    protected function portalPullAction(): Action
    {
        return $this->portalRowAction('portalPull', __('gshome.portals.card.button.pull'), Heroicon::OutlinedArrowPath, fn ($row, Publications $s, $user) => $s->pull($row, $user));
    }

    protected function portalPushAction(): Action
    {
        return $this->portalRowAction('portalPush', __('gshome.portals.card.button.push'), Heroicon::OutlinedArrowUpTray, fn ($row, Publications $s, $user) => $s->pushOurs($row, $user), 'primary');
    }

    protected function portalPayAction(): Action
    {
        return $this->portalRowAction('portalPay', __('gshome.portals.card.button.pay'), Heroicon::OutlinedCreditCard, fn ($row, Publications $s, $user) => $s->pay($row, $user), 'primary')
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => __('gshome.portals.card.pay_heading', ['portal' => __('gshome.portals.name.'.$this->portalArgument($arguments)->value)]))
            ->modalDescription(__('gshome.portals.card.pay_description'));
    }

    protected function portalPublishAction(): Action
    {
        return $this->portalRowAction('portalPublish', __('gshome.portals.card.button.publish'), Heroicon::OutlinedRocketLaunch, function (PortalPublication $row, Publications $s, $user, array $data): void {
            $this->portalAssertNotRemoved();
            $this->portalSaveCooperation($data);
            $s->publish($row, $user, is_bool($data['defaultExtras'] ?? null) ? $data['defaultExtras'] : null);
            $this->portalNotifyStarted($row);
        }, 'primary', withFailed: true, success: false)
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => __('gshome.portals.card.publish_heading', ['portal' => __('gshome.portals.name.'.$this->portalArgument($arguments)->value)]))
            ->modalDescription(__('gshome.portals.card.publish_description'))
            ->schema(fn (): array => [...CooperationFields::make(required: true), $this->portalExtrasField()])
            ->fillForm(function (array $arguments): array {
                $row = $this->portalLastRow($this->portalArgument($arguments));

                return $this->portalCooperationState() + ['defaultExtras' => $this->portalExtrasState($row === null ? null : ListingDraft::fromArray($row->payload), $row)];
            });
    }

    /**
     * Не хватает полей портала у живой строки: то же окно, но только недостающие поля; правка копии и публикация
     * той же строки (второго объявления нет).
     */
    protected function portalFillAndPublishAction(): Action
    {
        return Action::make('portalFillAndPublish')
            ->label(__('gshome.portals.card.button.fill_and_publish'))
            ->icon(Heroicon::OutlinedRocketLaunch)
            ->visible(fn (): bool => $this->portalsVisible())
            ->modalHeading(fn (array $arguments): string => __('gshome.portals.card.fill_heading', ['portal' => __('gshome.portals.name.'.$this->portalArgument($arguments)->value)]))
            ->modalDescription(__('gshome.portals.card.fill_description'))
            ->modalSubmitActionLabel(__('gshome.portals.card.fill_submit'))
            ->schema(fn (array $arguments): array => [...$this->portalForm($this->portalArgument($arguments), onlyMissing: true), ...CooperationFields::make(required: true)])
            ->fillForm(function (array $arguments): array {
                $portal = $this->portalArgument($arguments);
                $base = $this->portalBase($portal, false);

                return $this->portalCooperationState() + ($base === null ? [] : $this->portalFormState($base, $portal, onlyMissing: true));
            })
            ->action(function (array $arguments, array $data): void {
                $portal = $this->portalArgument($arguments);
                $row = $this->portalLiveRow($portal);
                $base = $this->portalBase($portal, false);
                // Пока окно было открыто, строка могла стать опубликованной: тогда editOurs записал бы копию,
                // а publish отказал — правка без публикации.
                if ($row === null || $base === null || $row->status !== PublicationStatus::Draft) {
                    Notification::make()->title(__('gshome.portals.action.not_allowed'))->danger()->send();

                    return;
                }
                $this->portalGuard(function () use ($row, $base, $data): void {
                    $this->portalAssertNotRemoved();
                    $this->portalSaveCooperation($data);
                    $service = app(Publications::class);
                    $service->editOurs($row, $this->viewer(), $this->portalDraftFrom($base, $data));
                    $service->publish($row->refresh(), $this->viewer());
                    $this->portalNotifyStarted($row->refresh());
                });
            });
    }

    protected function portalDiscardAction(): Action
    {
        return $this->portalRowAction('portalDiscard', __('gshome.portals.card.button.discard'), Heroicon::OutlinedTrash, fn ($row, Publications $s, $user) => $s->discardDraft($row, $user), 'danger')
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => __('gshome.portals.card.discard_heading', ['portal' => __('gshome.portals.name.'.$this->portalArgument($arguments)->value)]))
            ->modalDescription(__('gshome.portals.card.discard_description'));
    }

    /** «На портале его нет — снять»: исход неизвестен, человек проверил кабинет портала. Синхронно. */
    protected function portalDismissAction(): Action
    {
        return $this->portalRowAction('portalDismiss', __('gshome.portals.card.button.dismiss'), Heroicon::OutlinedXCircle, fn ($row, Publications $s, $user) => $s->dismissUnknown($row, $user), 'danger', success: __('gshome.portals.card.dismissed'))
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => __('gshome.portals.card.dismiss_heading', ['portal' => __('gshome.portals.name.'.$this->portalArgument($arguments)->value)]))
            ->modalDescription(__('gshome.portals.card.dismiss_description'));
    }

    /** «Сохранить в черновик» (первый раз и повторно): окно правки, затем задание. */
    /**
     * ss.ge публикует программа агента (JS Home Pro): подсказка, если она не привязана, не в сети или устарела.
     * Кнопку «Опубликовать» не прячем: статус из кеша (20 с) мог устареть. Сайт недоступен — подсказки нет.
     */
    private function portalCollectorHint(Portal $portal, User $viewer): ?string
    {
        if ($portal !== Portal::SsGe) {
            return null;
        }
        try {
            $status = app(CollectorBindings::class)->status($viewer);
        } catch (CollectorApiException) {
            return null;
        }

        return match (true) {
            ! $status->bound => __('gshome.portals.card.collector.not_bound'),
            ! $status->online => __('gshome.portals.card.collector.offline'),
            ! $status->portalsReady => __('gshome.portals.card.collector.too_old'),
            default => null,
        };
    }

    protected function portalSaveDraftAction(): Action
    {
        return Action::make('portalSaveDraft')
            ->label(__('gshome.portals.card.button.save_draft'))
            ->icon(Heroicon::OutlinedDocumentArrowUp)
            ->visible(fn (): bool => $this->portalsVisible())
            ->modalHeading(fn (array $arguments): string => __('gshome.portals.card.save_heading', ['portal' => __('gshome.portals.name.'.$this->portalArgument($arguments)->value)]))
            ->schema(fn (array $arguments): array => $this->portalForm($this->portalArgument($arguments)))
            ->fillForm(function (array $arguments): array {
                $portal = $this->portalArgument($arguments);
                $base = $this->portalBase($portal, true);

                return $base === null ? [] : $this->portalFormState($base, $portal);
            })
            ->action(function (array $arguments, array $data): void {
                $portal = $this->portalArgument($arguments);
                $pin = $this->pin();
                $base = $this->portalBase($portal, true);
                if ($pin === null || $base === null) {
                    Notification::make()->title(__('gshome.portals.card.no_listing'))->danger()->send();

                    return;
                }
                $this->portalGuard(
                    fn () => app(Publications::class)->saveDraft($pin, $this->viewer(), $portal, $this->portalDraftFrom($base, $data)),
                    __('gshome.portals.card.started'),
                );
            });
    }

    /**
     * «Опубликовать» одним нажатием, когда живой строки нет: то же окно, что у черновика, кнопка окна — «Опубликовать»
     * (это и подтверждение: объявление станет публичным). Задание сохранит черновик и опубликует; не хватает полей
     * портала — сначала соберёт полную информацию с сайта.
     */
    protected function portalPublishNewAction(): Action
    {
        return Action::make('portalPublishNew')
            ->label(__('gshome.portals.card.button.publish'))
            ->icon(Heroicon::OutlinedRocketLaunch)
            ->visible(fn (): bool => $this->portalsVisible())
            ->modalHeading(fn (array $arguments): string => __('gshome.portals.card.publish_new_heading', ['portal' => __('gshome.portals.name.'.$this->portalArgument($arguments)->value)]))
            ->modalDescription(__('gshome.portals.card.publish_new_description'))
            ->modalSubmitActionLabel(__('gshome.portals.card.publish_new_submit'))
            ->schema(fn (array $arguments): array => [...CooperationFields::make(required: true), ...$this->portalForm($this->portalArgument($arguments))])
            ->fillForm(function (array $arguments): array {
                $portal = $this->portalArgument($arguments);
                $base = $this->portalBase($portal, true);

                return $this->portalCooperationState() + ($base === null ? [] : $this->portalFormState($base, $portal));
            })
            ->action(function (array $arguments, array $data): void {
                $portal = $this->portalArgument($arguments);
                $pin = $this->pin();
                $base = $this->portalBase($portal, true);
                if ($pin === null || $base === null) {
                    Notification::make()->title(__('gshome.portals.card.no_listing'))->danger()->send();

                    return;
                }
                $this->portalGuard(function () use ($pin, $portal, $base, $data): void {
                    $this->portalAssertNotRemoved();
                    $this->portalSaveCooperation($data);
                    $row = app(Publications::class)->saveAndPublish($pin, $this->viewer(), $portal, $this->portalDraftFrom($base, $data));
                    $this->portalNotifyStarted($row);
                });
            });
    }

    /**
     * Общая кнопка — когда на обоих порталах можно начать публикацию заново; иначе у каждого свои кнопки.
     *
     * @param  list<array<string, mixed>>|null  $cards  уже собранные карточки: их сборка спрашивает программу ss.ge
     */
    public function portalCanPublishBoth(?array $cards = null): bool
    {
        $cards ??= $this->portalCards();

        return $cards !== [] && collect($cards)->every(fn (array $card): bool => $card['can']['publishNew']);
    }

    /**
     * «Опубликовать на обоих»: одно окно, две независимые публикации — отказ одного портала другой не останавливает.
     * Списки — только значения, которые знают оба портала.
     */
    protected function portalPublishBothAction(): Action
    {
        return Action::make('portalPublishBoth')
            ->label(__('gshome.portals.card.button.publish_both'))
            ->icon(Heroicon::OutlinedRocketLaunch)
            ->visible(fn (): bool => $this->portalCanPublishBoth())
            ->modalHeading(__('gshome.portals.card.publish_both_heading'))
            ->modalDescription(__('gshome.portals.card.publish_new_description'))
            ->modalSubmitActionLabel(__('gshome.portals.card.publish_new_submit'))
            ->schema(fn (): array => [...CooperationFields::make(required: true), ...$this->portalForm(Portal::MyHome, with: Portal::SsGe)])
            ->fillForm(function (): array {
                $base = $this->portalBase(Portal::MyHome, true);

                return $this->portalCooperationState() + ($base === null ? [] : $this->portalFormState($base, Portal::MyHome));
            })
            ->action(function (array $data): void {
                $ready = false;
                $this->portalGuard(function () use ($data, &$ready): void {
                    $this->portalAssertNotRemoved();
                    $this->portalSaveCooperation($data);
                    $ready = true;
                });
                $pin = $this->pin();
                if (! $ready || $pin === null) {
                    return;
                }
                foreach (Portal::cases() as $portal) {
                    $base = $this->portalBase($portal, true);
                    if ($base === null) {
                        Notification::make()->title(__('gshome.portals.card.no_listing'))->danger()->send();

                        return;
                    }
                    $fields = $data;
                    if ($portal === Portal::MyHome && $base->propertyType === 'commercial') {
                        unset($fields['buildingStatus']); // это поле у коммерции просит только ss.ge
                    }
                    $draft = $this->portalDraftFrom($base, $fields);
                    $data['description'] = $draft->description; // уже без номеров: второй раз об этом не сообщаем
                    $this->portalGuard(
                        fn () => $this->portalNotifyStarted(app(Publications::class)->saveAndPublish($pin, $this->viewer(), $portal, $draft), $portal),
                        portal: $portal,
                    );
                }
            });
    }

    /** @return array<string, mixed> */
    private function portalCooperationState(): array
    {
        $pin = $this->pin();

        return $pin === null ? [] : CooperationFields::state($pin);
    }

    /**
     * Сотрудничество из окна публикации — на участие: его и показывает «Драйв». Остальные поля реестра — как были.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws CrmForbidden
     */
    private function portalSaveCooperation(array $data): void
    {
        $pin = $this->pin() ?? throw new CrmForbidden('Publication without a pin.');
        app(Pins::class)->saveRegister($pin, [
            ...$data,
            'register_address' => $pin->register_address,
            'owner_price' => $pin->owner_price,
            'owner_currency' => $pin->owner_currency ?? $pin->agreed_currency ?? 'USD',
        ], $this->viewer());
        unset($this->pin, $this->object);
    }

    /** Публикация принята: сразу в задание или сначала сбор полной информации с сайта — разными словами. */
    private function portalNotifyStarted(PortalPublication $row, ?Portal $portal = null): void
    {
        unset($this->portalMoneySeen[$row->id]); // новый итог публикации — окно «нет денег» снова можно показать
        $collecting = $row->action === PortalAction::COLLECT;
        Notification::make()
            ->title(($portal === null ? '' : __('gshome.portals.name.'.$portal->value).': ').__($collecting ? 'gshome.portals.card.started_collect' : 'gshome.portals.card.started'))
            ->{$collecting ? 'info' : 'success'}()
            ->send();
    }

    /** Окно «на счёте портала нет денег»: открывает portalPoll(), один раз на итог публикации. */
    protected function portalNoMoneyAction(): Action
    {
        return Action::make('portalNoMoney')
            ->visible(fn (): bool => $this->portalsVisible())
            ->modalIcon(Heroicon::OutlinedBanknotes)
            ->modalIconColor('warning')
            ->modalHeading(fn (array $arguments): string => __('gshome.portals.card.money.title', ['portal' => __('gshome.portals.name.'.$this->portalArgument($arguments)->value)]))
            ->modalDescription(fn (array $arguments): string => __('gshome.portals.card.money.'.(($arguments['kind'] ?? null) === 'unpaid' ? 'unpaid' : 'limit'), ['portal' => __('gshome.portals.name.'.$this->portalArgument($arguments)->value)]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('gshome.portals.card.money.close'))
            ->extraModalFooterActions(fn (array $arguments): array => [
                Action::make('portalCabinet')
                    ->label(__('gshome.portals.card.money.open', ['portal' => __('gshome.portals.name.'.$this->portalArgument($arguments)->value)]))
                    ->url($this->portalArgument($arguments)->cabinetUrl(), shouldOpenInNewTab: true),
            ]);
    }

    /** «Изменить»: только наша копия, на портал не уходит. */
    protected function portalEditAction(): Action
    {
        return Action::make('portalEdit')
            ->label(__('gshome.portals.card.button.edit'))
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->visible(fn (): bool => $this->portalsVisible())
            ->modalHeading(fn (array $arguments): string => __('gshome.portals.card.edit_heading', ['portal' => __('gshome.portals.name.'.$this->portalArgument($arguments)->value)]))
            ->modalDescription(__('gshome.portals.card.edit_help'))
            ->schema(fn (array $arguments): array => $this->portalForm($this->portalArgument($arguments)))
            ->fillForm(function (array $arguments): array {
                $portal = $this->portalArgument($arguments);
                $base = $this->portalBase($portal, false);

                return $base === null ? [] : $this->portalFormState($base, $portal);
            })
            ->action(function (array $arguments, array $data): void {
                $portal = $this->portalArgument($arguments);
                $row = $this->portalLiveRow($portal);
                $base = $this->portalBase($portal, false);
                if ($row === null || $base === null) {
                    Notification::make()->title(__('gshome.portals.action.not_allowed'))->danger()->send();

                    return;
                }
                $this->portalGuard(
                    fn () => app(Publications::class)->editOurs($row, $this->viewer(), $this->portalDraftFrom($base, $data)),
                    __('gshome.portals.card.edited'),
                );
            });
    }

    /** «Принять с портала»: поля — из чекбоксов блока расхождений. */
    public function portalAccept(string $portal): void
    {
        $portal = $this->portalArgument(['portal' => $portal]);
        $row = $this->portalLiveRow($portal);
        $fields = array_values(array_filter((array) ($this->acceptFields[$portal->value] ?? []), is_string(...)));
        if ($row === null) {
            Notification::make()->title(__('gshome.portals.action.not_allowed'))->danger()->send();

            return;
        }
        if ($fields === []) {
            Notification::make()->title(__('gshome.portals.card.no_fields'))->warning()->send();

            return;
        }

        $this->portalGuard(function () use ($row, $fields, $portal): void {
            app(Publications::class)->acceptPortal($row, $this->viewer(), $fields);
            $this->acceptFields[$portal->value] = [];
            $row->refresh();
            $accepted = $row->portal_state['fields']['description'] ?? null;
            if (in_array('description', $fields, true) && is_string($accepted) && trim(str_replace(["\r\n", "\r"], "\n", $accepted)) !== trim((string) ($row->payload['description'] ?? ''))) {
                Notification::make()->title(__('gshome.portals.card.scrubbed'))->info()->send();
            }
        }, __('gshome.portals.card.accepted'));
    }

    // --- Окно правки ---

    /**
     * Наша копия для окна. Есть строка — её payload; нет — собирается из Real Estate (номера собственника вырезаны,
     * контакт — нажавший). Контакт у живой строки сервис всё равно берёт со строки.
     */
    private function portalBase(Portal $portal, bool $withBuilder): ?ListingDraft
    {
        $row = $this->portalLastRow($portal);
        $payload = $row !== null && $row->payload !== [] ? ListingDraft::fromArray($row->payload) : null;

        if ($payload !== null && $row !== null && $row->status->isActive()) {
            return $payload;
        }
        if (! $withBuilder) {
            return $payload;
        }

        $listing = $this->currentListing();
        if ($listing === null) {
            return null;
        }
        // Прежняя (failed/removed) строка: свежая сборка из Real Estate + правки агента (DraftBuilder::rebuild,
        // то же правило, что у публикации после сбора полной информации). Контакт — нажавшего.
        $builder = app(DraftBuilder::class);

        return $payload === null || $row === null
            ? $builder->build($listing, $this->viewer())
            : $builder->rebuild($listing, $this->viewer(), $row->payload);
    }

    /**
     * @return array<string, mixed>
     */
    private function portalFormState(ListingDraft $draft, Portal $portal, bool $onlyMissing = false): array
    {
        if ($onlyMissing) {
            $state = ['defaultExtras' => $this->portalExtrasState($draft, $this->portalLastRow($portal))];
            foreach ($this->portalMissingKeys($portal, $draft) as $key) {
                match ($key) {
                    'coordinates' => $state += ['lat' => $draft->lat, 'lng' => $draft->lng],
                    'condition' => $state['condition'] = $draft->condition,
                    'building_status' => $state['buildingStatus'] = $draft->buildingStatus,
                    'commercial_type' => $state['commercialType'] = $draft->commercialType,
                    'house_area' => $state['areaTotal'] = $draft->areaTotal,
                    'yard_area' => $state['yardArea'] = $draft->yardArea,
                    default => null,
                };
            }

            return $state;
        }

        return [
            'priceGel' => $draft->priceGel, 'priceUsd' => $draft->priceUsd,
            'currency' => in_array($draft->currency, ['GEL', 'USD'], true) ? $draft->currency : 'GEL',
            'description' => DraftBuilder::plainText($draft->description), // старые строки могли сохранить HTML из Real Estate
            'photos' => array_map(fn (string $url): array => ['url' => $url], $draft->photoUrls),
            'street' => $draft->street, 'streetNumber' => $draft->streetNumber, 'district' => $draft->district,
            'lat' => $draft->lat, 'lng' => $draft->lng,
            'condition' => $draft->condition, 'buildingStatus' => $draft->buildingStatus, 'commercialType' => $draft->commercialType,
            'areaTotal' => $draft->areaTotal, 'yardArea' => $draft->yardArea,
            'defaultExtras' => $this->portalExtrasState($draft, $this->portalLastRow($portal)),
        ];
    }

    /**
     * Галочка «дополнительная информация по умолчанию»: включена, пока агент её не снял. Объявление, вышедшее до её
     * появления, — выключена: правка цены не должна заодно поменять ему ремонт и удобства.
     */
    private function portalExtrasState(?ListingDraft $draft, ?PortalPublication $row): bool
    {
        return $draft->defaultExtras ?? $row?->status !== PublicationStatus::Published;
    }

    private function portalExtrasField(): Checkbox
    {
        return Checkbox::make('defaultExtras')->label(__('gshome.portals.card.form.default_extras'))
            ->helperText(__('gshome.portals.card.form.default_extras_hint'))->live();
    }

    /** @param  array<string, mixed>  $data */
    private function portalDraftFrom(ListingDraft $base, array $data): ListingDraft
    {
        $patch = [];
        if (is_bool($data['defaultExtras'] ?? null)) {
            $patch['defaultExtras'] = $data['defaultExtras'];
        }
        if (array_key_exists('photos', $data)) {
            $patch['photoUrls'] = array_values(array_filter(array_map(
                fn (mixed $photo): string => is_array($photo) && is_string($photo['url'] ?? null) ? $photo['url'] : '',
                (array) $data['photos'],
            ), fn (string $url): bool => $url !== ''));
        }
        if (array_key_exists('description', $data)) {
            // Описание из окна чистим на сервере при каждой отправке: агент мог вставить номер собственника.
            $typed = (string) $data['description'];
            $listing = $this->currentListing();
            $description = PhoneScrubber::scrub($typed, $listing === null ? [] : DraftBuilder::ownerPhones($listing));
            if ($description !== $typed) {
                Notification::make()->title(__('gshome.portals.card.scrubbed'))->info()->send();
            }
            $patch['description'] = $description;
        }
        // Улица и номер дома теперь правятся руками: номер собственника, вставленный с адресом, на портал не уходит.
        foreach (['street', 'streetNumber'] as $key) {
            if (is_string($data[$key] ?? null) && $data[$key] !== '') {
                $listing ??= $this->currentListing();
                $data[$key] = PhoneScrubber::scrub($data[$key], $listing === null ? [] : DraftBuilder::ownerPhones($listing));
            }
        }
        $touched = $base->agentEdited;
        foreach (['priceGel', 'priceUsd', 'currency', ...DraftBuilder::PLACE_FIELDS] as $key) {
            if (array_key_exists($key, $data)) {
                $patch[$key] = $data[$key] === '' ? null : $data[$key];
                // Место/состояние/площади: запоминаем, что агент их изменил, — иначе пересборка возьмёт свежее с сайта.
                if (in_array($key, DraftBuilder::PLACE_FIELDS, true) && ! self::portalSameValue($base->{$key}, $patch[$key])) {
                    $touched[] = $key;
                }
            }
        }
        $patch['agentEdited'] = array_values(array_unique($touched));

        return ListingDraft::fromArray(array_replace($base->toArray(), $patch));
    }

    private static function portalSameValue(mixed $old, mixed $new): bool
    {
        if (is_numeric($old) && is_numeric($new)) {
            return abs((float) $old - (float) $new) < 1e-9;
        }

        return ($old === null || $old === '' ? null : (string) $old) === ($new === null || $new === '' ? null : (string) $new);
    }

    /**
     * @param  ?Portal  $with  второй портал того же окна («Опубликовать на обоих»)
     * @return list<mixed>
     */
    private function portalForm(Portal $portal, bool $onlyMissing = false, ?Portal $with = null): array
    {
        $portals = array_values(array_filter([$portal, $with]));
        $ssge = in_array(Portal::SsGe, $portals, true);
        /** @var Closure(string, string): array<string, string> $slugs значения, которые знают все порталы окна */
        $slugs = fn (string $dictionary, string $table): array => array_intersect_key(...array_map(
            fn (Portal $p): array => $this->portalSlugOptions($p, $dictionary, $table), $portals,
        ));
        $base = $this->portalBase($portal, ! $onlyMissing) ?? $this->portalBase($portal, false);
        $missing = $base === null ? [] : array_merge(...array_map(fn (Portal $p): array => $this->portalMissingKeys($p, $base), $portals));
        if ($onlyMissing) {
            return $this->portalMissingFields($portal, $missing);
        }

        // С галочкой состояние и статус здания берутся из набора: поля, которые ни на что не влияют, не показываем.
        $manual = fn (Get $get): bool => ! $get('defaultExtras');
        $isCurrency = fn (string $code): Closure => fn (Get $get): bool => $get('currency') === $code;
        $showHouseAreas = $base !== null && in_array($base->propertyType, ['house', 'dacha'], true);
        $fields = [
            Select::make('currency')->label(__('gshome.portals.card.form.currency'))
                ->options(['GEL' => '₾ GEL', 'USD' => '$ USD'])->required()->live()->native(false),
            TextInput::make('priceGel')->label(__('gshome.portals.card.form.price_gel'))->numeric()->minValue(0)
                ->required($isCurrency('GEL'))->validationMessages(['required' => __('gshome.portals.card.form.price_required')]),
            TextInput::make('priceUsd')->label(__('gshome.portals.card.form.price_usd'))->numeric()->minValue(0)
                ->required($isCurrency('USD'))->validationMessages(['required' => __('gshome.portals.card.form.price_required')]),
            Textarea::make('description')->label(__('gshome.portals.card.form.description'))->rows(8),
            TextInput::make('street')->label(__('gshome.portals.card.form.street')),
            TextInput::make('streetNumber')->label(__('gshome.portals.card.form.street_number')),
            Select::make('district')->label(__('gshome.portals.card.form.district'))
                ->options(fn (): array => $this->portalDistrictChoices($base))
                // Выбирать не из чего (у объявления нет города, справочник не ответил) — не держим окно: черновик
                // сохраняется, недостающее проверит публикация.
                ->searchable()->required(fn (): bool => $this->portalDistrictChoices($base) !== [])
                ->validationMessages(['required' => __('gshome.portals.card.form.district_required')]),
            ...($ssge ? [Text::make(__('gshome.portals.card.form.ssge_place_hint'))] : []),
            TextInput::make('lat')->label(__('gshome.portals.card.form.lat'))->numeric()->minValue(-90)->maxValue(90),
            TextInput::make('lng')->label(__('gshome.portals.card.form.lng'))->numeric()->minValue(-180)->maxValue(180),
            $this->portalExtrasField(),
            Select::make('condition')->label(__('gshome.portals.card.form.condition'))
                ->visible($manual)
                // Текущее значение черновика — в списке, даже если у портала нет его кода: иначе Select отверг бы
                // поле, которое агент не трогал, и окно не сохранилось бы.
                ->options(fn (): array => $slugs('conditions', 'conditions') + ($base?->condition ? [$base->condition => $base->condition] : []))
                ->searchable()->native(false),
        ];
        $commercial = $base?->propertyType === 'commercial';
        // Кодов ещё нет — поля нет: справочник отвечает 404, а отправка всё равно закрыта.
        if ($commercial && $this->portalClosedText($portal) === null) {
            // Вид, которого портал не знает, в список не попадает: агент выбирает другой, похожий не подставляем.
            $fields[] = Select::make('commercialType')->label(__('gshome.portals.card.form.commercial_type'))
                ->options(fn (): array => $slugs('commercial-types', 'commercial_types'))
                ->searchable()->native(false)->required();
        }
        // У коммерции MyHome статуса здания нет: в этом поле у него вид помещения.
        if (! $commercial || $ssge) {
            $fields[] = Select::make('buildingStatus')->label(__('gshome.portals.card.form.building_status'))
                ->options(fn (): array => ($commercial ? $this->portalSlugOptions(Portal::SsGe, 'building-statuses', 'building_statuses') : $slugs('building-statuses', 'building_statuses'))
                    + ($base?->buildingStatus ? [$base->buildingStatus => $base->buildingStatus] : []))
                // Объявления MyHome статуса здания у коммерции не содержат: сбор его не даст, просим сразу.
                ->native(false)->required($commercial)->visible($manual);
        }
        if ($showHouseAreas || in_array('house_area', $missing, true)) {
            $fields[] = TextInput::make('areaTotal')->label(__('gshome.portals.card.form.house_area'))->numeric()->minValue(0);
        }
        if ($showHouseAreas || in_array('yard_area', $missing, true)) {
            $fields[] = TextInput::make('yardArea')->label(__('gshome.portals.card.form.yard_area'))->numeric()->minValue(0);
        }
        $photoCount = $base === null ? 0 : count($base->photoUrls);
        $lastPhotos = $this->portalLastRow($portal)?->payload['photoUrls'] ?? null;
        if (is_array($lastPhotos)) {
            $photoCount = max($photoCount, count($lastPhotos));
        }
        $fields[] = Repeater::make('photos')->label(__('gshome.portals.card.form.photos'))
            ->schema([
                Hidden::make('url'),
                Image::make(fn (Get $get): string => (string) $get('url'), '')->imageHeight('5rem'),
            ])
            ->reorderable()->deletable()->addable(false)->grid(3)
            ->helperText($portal === Portal::MyHome && $photoCount > 10
                ? __('gshome.portals.card.form.photos_myhome_hint')
                : null)
            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail) use ($portal): void {
                $urls = array_map(fn (mixed $p): string => is_array($p) ? (string) ($p['url'] ?? '') : '', (array) $value);
                if (count($urls) > 20) {
                    $fail(__('gshome.portals.card.form.photos_max'));

                    return;
                }
                if (count(array_unique($urls)) !== count($urls)) {
                    $fail(__('gshome.portals.card.form.photos_dup'));

                    return;
                }
                // Адрес приходит с клиента: принимаем только фото, которые уже есть в нашей копии или в объявлении.
                if (array_diff($urls, $this->portalAllowedPhotos($portal)) !== []) {
                    $fail(__('gshome.portals.card.invalid'));
                }
            });

        return $fields;
    }

    /**
     * @param  list<string>  $missing
     * @return list<mixed>
     */
    private function portalMissingFields(Portal $portal, array $missing): array
    {
        $manual = fn (Get $get): bool => ! $get('defaultExtras'); // с галочкой состояние и статус здания — из набора
        $fields = [$this->portalExtrasField()];
        if (in_array('coordinates', $missing, true)) {
            $fields[] = TextInput::make('lat')->label(__('gshome.portals.card.form.lat'))->numeric()->minValue(-90)->maxValue(90)->required();
            $fields[] = TextInput::make('lng')->label(__('gshome.portals.card.form.lng'))->numeric()->minValue(-180)->maxValue(180)->required();
        }
        if (in_array('condition', $missing, true)) {
            $fields[] = Select::make('condition')->label(__('gshome.portals.card.form.condition'))
                ->options(fn (): array => $this->portalSlugOptions($portal, 'conditions', 'conditions'))
                ->searchable()->native(false)->required()->visible($manual);
        }
        if (in_array('commercial_type', $missing, true)) {
            $fields[] = Select::make('commercialType')->label(__('gshome.portals.card.form.commercial_type'))
                ->options(fn (): array => $this->portalSlugOptions($portal, 'commercial-types', 'commercial_types'))
                ->searchable()->native(false)->required();
        }
        if (in_array('building_status', $missing, true)) {
            $fields[] = Select::make('buildingStatus')->label(__('gshome.portals.card.form.building_status'))
                ->options(fn (): array => $this->portalSlugOptions($portal, 'building-statuses', 'building_statuses'))
                ->native(false)->required()->visible($manual);
        }
        if (in_array('house_area', $missing, true)) {
            $fields[] = TextInput::make('areaTotal')->label(__('gshome.portals.card.form.house_area'))->numeric()->minValue(0)->required();
        }
        if (in_array('yard_area', $missing, true)) {
            $fields[] = TextInput::make('yardArea')->label(__('gshome.portals.card.form.yard_area'))->numeric()->minValue(0)->required();
        }

        return $fields;
    }

    /** Чего не хватает без галочки доп. информации: её могут снять прямо в окне. @return list<string> */
    private function portalMissingKeys(Portal $portal, ListingDraft $draft): array
    {
        $draft = ListingDraft::fromArray(['defaultExtras' => false] + $draft->toArray());

        return rescue(fn (): array => PublishRequirements::missing($portal, $draft), [], report: false) ?? [];
    }

    /** @return array<string, string> значение для черновика ⇒ подпись */
    private function portalDistrictChoices(?ListingDraft $base): array
    {
        $options = $this->portalDistrictOptions();
        if ($base?->district && ! isset($options[$base->district])) {
            $options[$base->district] = $base->district;
        }

        return $options;
    }

    /**
     * Значение — грузинское название (MyHome кладёт район в адрес на всех языках одной строкой: название не должно
     * зависеть от языка агента), подпись — на языке смотрящего.
     *
     * @return array<string, string>
     */
    private function portalDistrictOptions(): array
    {
        $cityId = $this->currentListing()?->cityId;
        if ($cityId === null) {
            return [];
        }
        $rows = rescue(fn () => app(RealEstateClient::class)->dictionary('districts', ['city_id' => $cityId]), collect(), report: false);
        $options = [];
        foreach ($rows ?? [] as $row) {
            if (! is_array($row)) {
                continue;
            }
            $title = RealEstateClient::title($row);
            $value = is_string($row['title_ka'] ?? null) && $row['title_ka'] !== '' ? $row['title_ka'] : $title;
            if ($value !== '') {
                $options[$value] = $title;
            }
        }

        return $options;
    }

    /**
     * Только значения справочника, которые портал знает (PortalTables): иначе выбор пройдёт форму, а публикация снова скажет
     * «нет поля» — «Заполнить и опубликовать» по кругу. Коды порталов не прочитать — весь список.
     *
     * @return array<string, string> slug ⇒ title
     */
    private function portalSlugOptions(Portal $portal, string $dictionary, string $table): array
    {
        $known = rescue(fn (): array => PortalTables::known($portal->value, $table), null, report: false) ?: null;
        $options = [];
        foreach (rescue(fn () => app(RealEstateClient::class)->dictionary($dictionary), collect(), report: false) ?? [] as $row) {
            if (! is_array($row) || ! is_string($row['slug'] ?? null) || $row['slug'] === '') {
                continue;
            }
            if (is_array($known) && ! in_array($row['slug'], $known, true)) {
                continue;
            }
            $options[$row['slug']] = RealEstateClient::title($row);
        }

        return $options;
    }

    /** @return list<string> */
    private function portalAllowedPhotos(Portal $portal): array
    {
        $row = $this->portalLastRow($portal);
        $own = $row !== null && $row->payload !== [] ? ListingDraft::fromArray($row->payload)->photoUrls : [];
        $listing = $this->currentListing();

        return array_values(array_unique([...$own, ...array_column($listing->images ?? [], 'url')]));
    }
}
