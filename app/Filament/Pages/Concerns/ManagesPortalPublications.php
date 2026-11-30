<?php

namespace App\Filament\Pages\Concerns;

use App\Crm\Exceptions\CrmForbidden;
use App\Crm\Pins;
use App\Filament\Pages\MyPortals;
use App\Models\PortalPublication;
use App\Portals\DraftBuilder;
use App\Portals\Exceptions\AlreadyPublished;
use App\Portals\Exceptions\PortalRejected;
use App\Portals\Exceptions\PortalSlotBusy;
use App\Portals\ListingDraft;
use App\Portals\PhoneScrubber;
use App\Portals\Portal;
use App\Portals\PortalAccounts;
use App\Portals\PortalDiff;
use App\Portals\Publications;
use App\Portals\PublicationStatus;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Image;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Секция «Порталы» карточки объекта: по карточке на MyHome и ss.ge, действия вызывают App\Portals\Publications.
 * Права и учётки проверяет сервис; здесь — только показ, окно правки и перевод отказов в уведомления.
 * Нужны на странице: pin(): ?ListingPin, viewer(): User, currentListing(): ?Listing.
 */
trait ManagesPortalPublications
{
    /** Портал ⇒ отмеченные поля «Принять с портала». Не Locked: чекбоксы пишут сюда с клиента, список проверяет сервис. */
    public array $acceptFields = [];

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

        return $pin !== null && PortalPublication::query()->where('listing_pin_id', $pin->id)->whereNotNull('action')->exists();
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

        $rows = PortalPublication::query()->where('listing_pin_id', $pin->id)->orderByDesc('id')->get()
            ->groupBy(fn (PortalPublication $row): string => $row->portal->value);

        return array_map(fn (Portal $portal): array => $this->portalCard($portal, $rows->get($portal->value) ?? new Collection), Portal::cases());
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
            'connect' => false, 'blocked' => null, 'chips' => [], 'synced' => null, 'error' => null,
            'diff' => [], 'acceptable' => false, 'oursChanged' => false,
            'can' => ['saveDraft' => false, 'publish' => false, 'edit' => false, 'pull' => false, 'push' => false, 'discard' => false, 'dismiss' => false],
        ];

        $busy = $row?->action !== null;
        $blocked = null;
        $mayUse = false; // вправе пользоваться учёткой строки (её состояние — отдельно, в $blocked)
        if ($row !== null && ($live !== null || $row->status === PublicationStatus::Failed)) {
            try {
                $service->authorizeAccountUse($row, $viewer);
                $mayUse = true;
                $service->accountOf($row, false);
            } catch (PortalRejected $e) {
                $blocked = $e->getMessage();
            }
        }
        $card['blocked'] = $live !== null ? $blocked : null;

        if ($row !== null) {
            $card['chips'] = $this->portalChips($row);
            $card['error'] = $busy ? null : $row->error;
            $card['synced'] = $row->synced_at?->timezone(config('app.timezone'))->format('d.m H:i');
        }

        if ($live === null) {
            // «Опубликовать» повторяет строку с её учётки (правило authorizeAccountUse), а не с учётки нажавшего.
            $card['can']['publish'] = $row?->status === PublicationStatus::Failed && $blocked === null;
            $card['blocked'] = $row?->status === PublicationStatus::Failed ? $blocked : null;
            // Новый черновик (или повтор после ошибки/снятия) — с учётки нажавшего.
            if (app(PortalAccounts::class)->current($viewer, $portal) === null) {
                $card['connect'] = true;
            } else {
                $card['can']['saveDraft'] = true;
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

        $card['can'] = [
            'saveDraft' => in_array($status, [PublicationStatus::Queued, PublicationStatus::Draft], true),
            'publish' => in_array($status, [PublicationStatus::Queued, PublicationStatus::Draft], true),
            'edit' => in_array($status, [PublicationStatus::Draft, PublicationStatus::Published], true),
            'pull' => in_array($status, [PublicationStatus::Published, PublicationStatus::Unknown], true) && $live->external_id !== null,
            'push' => $status === PublicationStatus::Published && $live->external_id !== null && ($card['diff'] !== [] || $card['oursChanged']),
            'discard' => $status === PublicationStatus::Draft,
            'dismiss' => $status === PublicationStatus::Unknown,
        ];

        return $card;
    }

    /** @return list<array{label: string, color: string, url: ?string}> */
    private function portalChips(PortalPublication $row): array
    {
        if ($row->action !== null) {
            return [['label' => __('gshome.portals.card.action.'.$row->action), 'color' => 'info', 'url' => null]];
        }

        $chips = [match ($row->status) {
            PublicationStatus::Draft => ['label' => __('gshome.portals.card.status.draft'), 'color' => 'gray', 'url' => null],
            PublicationStatus::Queued => ['label' => __('gshome.portals.card.status.queued'), 'color' => 'gray', 'url' => null],
            PublicationStatus::Publishing => ['label' => __('gshome.portals.card.status.publishing'), 'color' => 'info', 'url' => null],
            PublicationStatus::Published => [
                'label' => $row->external_number !== null ? __('gshome.portals.card.status.published_number', ['number' => $row->external_number]) : __('gshome.portals.card.status.published'),
                'color' => 'success', 'url' => $this->portalSafeUrl($row->external_url),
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
    private function portalGuard(Closure $do, ?string $success = null): void
    {
        try {
            $do();
        } catch (PortalSlotBusy) {
            Notification::make()->title(__('gshome.portals.action.ssge_slot_busy'))->danger()->send();

            return;
        } catch (AlreadyPublished) {
            Notification::make()->title(__('gshome.portals.card.already'))->danger()->send();

            return;
        } catch (PortalRejected $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        } catch (CrmForbidden) {
            Notification::make()->title(__('gshome.portals.card.forbidden'))->danger()->send();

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
    private function portalRowAction(string $name, string $label, Heroicon $icon, Closure $call, string $color = 'gray', bool $withFailed = false, ?string $success = null): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon($icon)
            ->color($color)
            ->visible(fn (): bool => $this->portalsVisible())
            ->action(function (array $arguments) use ($call, $withFailed, $success): void {
                $portal = $this->portalArgument($arguments);
                $row = $withFailed ? $this->portalLastRow($portal) : $this->portalLiveRow($portal);
                if ($row === null) {
                    Notification::make()->title(__('gshome.portals.action.not_allowed'))->danger()->send();

                    return;
                }
                $this->portalGuard(fn () => $call($row, app(Publications::class), $this->viewer()), $success ?? __('gshome.portals.card.started'));
            });
    }

    protected function portalPullAction(): Action
    {
        return $this->portalRowAction('portalPull', __('gshome.portals.card.button.pull'), Heroicon::OutlinedArrowPath, fn ($row, Publications $s, $user) => $s->pull($row, $user));
    }

    protected function portalPushAction(): Action
    {
        return $this->portalRowAction('portalPush', __('gshome.portals.card.button.push'), Heroicon::OutlinedArrowUpTray, fn ($row, Publications $s, $user) => $s->pushOurs($row, $user), 'primary');
    }

    protected function portalPublishAction(): Action
    {
        return $this->portalRowAction('portalPublish', __('gshome.portals.card.button.publish'), Heroicon::OutlinedRocketLaunch, fn ($row, Publications $s, $user) => $s->publish($row, $user), 'primary', withFailed: true)
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => __('gshome.portals.card.publish_heading', ['portal' => __('gshome.portals.name.'.$this->portalArgument($arguments)->value)]))
            ->modalDescription(__('gshome.portals.card.publish_description'));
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
    protected function portalSaveDraftAction(): Action
    {
        return Action::make('portalSaveDraft')
            ->label(__('gshome.portals.card.button.save_draft'))
            ->icon(Heroicon::OutlinedDocumentArrowUp)
            ->visible(fn (): bool => $this->portalsVisible())
            ->modalHeading(fn (array $arguments): string => __('gshome.portals.card.save_heading', ['portal' => __('gshome.portals.name.'.$this->portalArgument($arguments)->value)]))
            ->schema(fn (array $arguments): array => $this->portalForm($this->portalArgument($arguments)))
            ->fillForm(function (array $arguments): array {
                $base = $this->portalBase($this->portalArgument($arguments), true);

                return $base === null ? [] : $this->portalFormState($base);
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
                $base = $this->portalBase($this->portalArgument($arguments), false);

                return $base === null ? [] : $this->portalFormState($base);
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
        $built = app(DraftBuilder::class)->build($listing, $this->viewer());

        // Прежняя (failed/removed) строка: основа — свежая сборка из Real Estate (адрес, площади, участок — как сейчас),
        // поверх — только то, что агент правит в окне (цена, валюта, описание, фото). Контакт — нажавшего.
        if ($payload === null || $row === null) {
            return $built;
        }
        $edited = array_intersect_key($row->payload, array_flip(['priceGel', 'priceUsd', 'currency', 'description', 'photoUrls']));

        return ListingDraft::fromArray([...$built->toArray(), ...$edited]);
    }

    /** @return array<string, mixed> */
    private function portalFormState(ListingDraft $draft): array
    {
        return [
            'priceGel' => $draft->priceGel, 'priceUsd' => $draft->priceUsd,
            'currency' => in_array($draft->currency, ['GEL', 'USD'], true) ? $draft->currency : 'GEL',
            'description' => DraftBuilder::plainText($draft->description), // старые строки могли сохранить HTML из Real Estate
            'photos' => array_map(fn (string $url): array => ['url' => $url], $draft->photoUrls),
        ];
    }

    /** @param  array<string, mixed>  $data */
    private function portalDraftFrom(ListingDraft $base, array $data): ListingDraft
    {
        $photos = array_values(array_filter(array_map(
            fn (mixed $photo): string => is_array($photo) && is_string($photo['url'] ?? null) ? $photo['url'] : '',
            (array) ($data['photos'] ?? []),
        ), fn (string $url): bool => $url !== ''));

        // Описание из окна чистим на сервере при каждой отправке: агент мог вставить номер собственника.
        $typed = (string) ($data['description'] ?? '');
        $listing = $this->currentListing();
        $description = PhoneScrubber::scrub($typed, $listing === null ? [] : DraftBuilder::ownerPhones($listing));
        if ($description !== $typed) {
            Notification::make()->title(__('gshome.portals.card.scrubbed'))->info()->send();
        }

        return ListingDraft::fromArray(array_replace($base->toArray(), [
            'priceGel' => $data['priceGel'] ?? null, 'priceUsd' => $data['priceUsd'] ?? null,
            'currency' => $data['currency'] ?? $base->currency,
            'description' => $description,
            'photoUrls' => $photos,
        ]));
    }

    /** @return list<mixed> */
    private function portalForm(Portal $portal): array
    {
        $isCurrency = fn (string $code): Closure => fn (Get $get): bool => $get('currency') === $code;

        return [
            Select::make('currency')->label(__('gshome.portals.card.form.currency'))
                ->options(['GEL' => '₾ GEL', 'USD' => '$ USD'])->required()->live()->native(false),
            TextInput::make('priceGel')->label(__('gshome.portals.card.form.price_gel'))->numeric()->minValue(0)
                ->required($isCurrency('GEL'))->validationMessages(['required' => __('gshome.portals.card.form.price_required')]),
            TextInput::make('priceUsd')->label(__('gshome.portals.card.form.price_usd'))->numeric()->minValue(0)
                ->required($isCurrency('USD'))->validationMessages(['required' => __('gshome.portals.card.form.price_required')]),
            Textarea::make('description')->label(__('gshome.portals.card.form.description'))->rows(8),
            Repeater::make('photos')->label(__('gshome.portals.card.form.photos'))
                ->schema([
                    Hidden::make('url'),
                    Image::make(fn (Get $get): string => (string) $get('url'), '')->imageHeight('5rem'),
                ])
                ->reorderable()->deletable()->addable(false)->grid(3)
                ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail) use ($portal): void {
                    $urls = array_map(fn (mixed $p): string => is_array($p) ? (string) ($p['url'] ?? '') : '', (array) $value);
                    if (count($urls) > 10) {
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
                }),
        ];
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
