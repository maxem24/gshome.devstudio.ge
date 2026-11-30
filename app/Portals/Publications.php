<?php

namespace App\Portals;

use App\Access\OrgAccess;
use App\Crm\Exceptions\CrmForbidden;
use App\Crm\Journal;
use App\Crm\Pins;
use App\Jobs\PortalAction;
use App\Models\ListingPin;
use App\Models\PortalAccount;
use App\Models\PortalPublication;
use App\Models\User;
use App\Portals\Exceptions\AlreadyPublished;
use App\Portals\Exceptions\PortalOutcomeUnknown;
use App\Portals\Exceptions\PortalRejected;
use App\RealEstate\Exceptions\RealEstateException;
use App\RealEstate\RealEstateClient;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Состояние публикаций на порталах: права, учётка, жизненный цикл строки, журнал. Сеть здесь не трогаем —
 * это дело задания PortalAction: асинхронные действия только захватывают строку (action) и ставят задание,
 * а задание пишет итог через методы «итог задания» ниже.
 */
class Publications
{
    /** Через столько дней MyHome снимает объявление само. */
    private const MYHOME_TTL_DAYS = 30;

    public function __construct(private readonly Pins $pins, private readonly PortalAccounts $accounts = new PortalAccounts) {}

    /**
     * Ставит в очередь по одной записи на портал, всё или ничего.
     *
     * @param  list<Portal>  $portals
     * @return list<PortalPublication>
     *
     * @throws CrmForbidden пин закрыт или не ваш
     * @throws AlreadyPublished на одном из порталов уже есть живая публикация
     * @throws InvalidArgumentException черновик собран не для того, кто нажал (ошибка кода)
     * @throws PortalRejected у того, кто нажал, нет учётки на портале или вход на нём заведомо не пройдёт
     */
    public function start(ListingPin $pin, User $user, array $portals, ListingDraft $draft): array
    {
        if (! $pin->isActive() || ! $this->pins->canManage($pin, $user)) {
            throw new CrmForbidden('Cannot publish for this pin.');
        }

        // Черновик строят для того, кто нажал (DraftBuilder::build($listing, $user)): чужой номер — ошибка кода.
        if ($draft->contactPhone !== ($this->accounts->agentPhone($user) ?? '')) {
            throw new InvalidArgumentException('Draft contact phone is not the personal phone of the user who publishes.');
        }

        // Публикуем с учётки того, кто нажал (тимлид за агента — со своей). Все учётки — до первой строки: всё или ничего.
        $accounts = [];
        foreach ($portals as $portal) {
            $accounts[$portal->value] = $this->accountFor($user, $portal);
        }

        $payload = Secrets::scrub(get_object_vars($draft));

        try {
            return DB::transaction(function () use ($pin, $user, $portals, $draft, $payload, $accounts): array {
                $rows = [];
                foreach ($portals as $portal) {
                    $busy = PortalPublication::query()
                        ->where('listing_pin_id', $pin->id)
                        ->where('portal', $portal->value)
                        ->whereIn('status', $this->activeStatuses())
                        ->exists();
                    if ($busy) {
                        throw new AlreadyPublished("Already published or queued on {$portal->value}.");
                    }

                    $rows[] = $row = PortalPublication::query()->create([
                        'listing_pin_id' => $pin->id,
                        'user_id' => $user->id,
                        'portal_account_id' => $accounts[$portal->value]->id,
                        'account_login' => $accounts[$portal->value]->login,
                        'portal' => $portal,
                        'status' => PublicationStatus::Queued,
                        'contact_name' => $draft->contactName,
                        'contact_phone' => $draft->contactPhone,
                        'payload' => $payload,
                    ]);
                    $this->journal(Journal::PORTAL_PUBLISH_REQUESTED, $row);
                }

                return $rows;
            });
        } catch (UniqueConstraintViolationException $e) {
            // Гонка: параллельный запрос успел раньше проверки; индекс portal_publications_active — последняя защита.
            throw new AlreadyPublished('Already published or queued.', 0, $e);
        }
    }

    /**
     * «Сохранить в черновик». Живая строка (queued/draft) — обновляем её черновик с её учётки; контакт строки
     * не меняется, даже если форму собрал другой человек. Живой нет — новый черновик с учётки нажавшего:
     * переиспользуется последняя failed/removed строка, новая — только если нет ни одной.
     *
     * @throws CrmForbidden пин закрыт или не ваш
     * @throws AlreadyPublished на портале уже опубликовано (или исход неизвестен)
     * @throws PortalRejected нет учётки, учётка автора стёрта или вход заведомо не пройдёт; действие уже выполняется
     * @throws InvalidArgumentException новый черновик собран не для того, кто нажал (ошибка кода)
     */
    public function saveDraft(ListingPin $pin, User $user, Portal $portal, ListingDraft $draft): PortalPublication
    {
        $this->authorize($pin, $user);

        $active = $this->rowsOf($pin, $portal)->whereIn('status', $this->activeStatuses())->first();
        if ($active !== null) {
            $this->authorizeAccountUse($active, $user);
            if (! in_array($active->status, [PublicationStatus::Queued, PublicationStatus::Draft], true)) {
                throw new AlreadyPublished("Already published on {$portal->value}.");
            }
            $this->accountOf($active, true);
            $this->claim($active, PortalAction::SAVE_DRAFT, $user, ['payload' => $this->payloadFor($active, $draft), 'error' => null]);

            return $active;
        }

        if ($draft->contactPhone !== ($this->accounts->agentPhone($user) ?? '')) {
            throw new InvalidArgumentException('Draft contact phone is not the personal phone of the user who saves it.');
        }
        $account = $this->accountFor($user, $portal);
        $fresh = [
            'user_id' => $user->id,
            'portal_account_id' => $account->id,
            'account_login' => $account->login, // другой логин — другой кабинет: строка это заметит
            'status' => PublicationStatus::Queued,
            'contact_name' => $draft->contactName,
            'contact_phone' => $draft->contactPhone,
            'payload' => Secrets::scrub($draft->toArray()),
            // Прежняя жизнь строки (снятое объявление, ошибка) к новому черновику не относится; история — в журнале.
            'draft_id' => null, 'external_id' => null, 'external_url' => null, 'external_number' => null,
            'response' => null, 'error' => null, 'published_at' => null, 'expires_at' => null,
            'portal_state' => null, 'synced_at' => null, 'diff' => null, 'ours_changed_at' => null,
        ];

        $old = $this->rowsOf($pin, $portal)
            ->whereIn('status', [PublicationStatus::Failed->value, PublicationStatus::Removed->value])
            ->orderByDesc('id')
            ->first();
        if ($old !== null) {
            $this->claim($old, PortalAction::SAVE_DRAFT, $user, $fresh);

            return $old;
        }

        try {
            $row = DB::transaction(fn (): PortalPublication => PortalPublication::query()->create($fresh + [
                'listing_pin_id' => $pin->id,
                'portal' => $portal,
                'action' => PortalAction::SAVE_DRAFT,
            ]));
        } catch (UniqueConstraintViolationException $e) {
            throw new AlreadyPublished("Already published or queued on {$portal->value}.", 0, $e);
        }
        $this->dispatch($row, PortalAction::SAVE_DRAFT, $user, null);

        return $row;
    }

    /**
     * «Опубликовать» с учётки строки. Черновика ещё нет (первое сохранение не удалось) — задание сначала
     * сохранит черновик, затем опубликует.
     *
     * @throws CrmForbidden
     * @throws PortalRejected
     * @throws AlreadyPublished
     */
    public function publish(PortalPublication $publication, User $user): void
    {
        $this->authorizeRow($publication, $user);
        $this->allow($publication, [PublicationStatus::Draft, PublicationStatus::Queued, PublicationStatus::Failed]);
        $this->accountOf($publication, true);

        // Из failed — снова queued: queued никогда не остаётся итогом, неудача вернёт failed.
        $attributes = $publication->status === PublicationStatus::Failed ? ['status' => PublicationStatus::Queued, 'error' => null] : ['error' => null];
        $this->claim($publication, PortalAction::PUBLISH, $user, $attributes);
    }

    /**
     * «Подтянуть данные»: прочитать объявление с портала и сравнить с нашей копией.
     *
     * @throws CrmForbidden
     * @throws PortalRejected
     */
    public function pull(PortalPublication $publication, User $user): void
    {
        $this->authorizeRow($publication, $user);
        $this->allow($publication, [PublicationStatus::Published, PublicationStatus::Unknown]);
        if ($publication->external_id === null) {
            throw new PortalRejected(__('gshome.portals.action.not_allowed'));
        }
        $this->accountOf($publication, false);

        $this->claim($publication, PortalAction::PULL, $user);
    }

    /**
     * «Отправить наше на портал»: update() опубликованного нашей копией.
     *
     * @throws CrmForbidden
     * @throws PortalRejected
     */
    public function pushOurs(PortalPublication $publication, User $user): void
    {
        $this->authorizeRow($publication, $user);
        $this->allow($publication, [PublicationStatus::Published]);
        if ($publication->external_id === null) {
            throw new PortalRejected(__('gshome.portals.action.not_allowed'));
        }
        $this->accountOf($publication, true);

        $this->claim($publication, PortalAction::PUSH, $user, ['error' => null]);
    }

    /**
     * «Удалить черновик» на портале; строка — removed, место свободно.
     *
     * @throws CrmForbidden
     * @throws PortalRejected
     */
    public function discardDraft(PortalPublication $publication, User $user): void
    {
        $this->authorizeRow($publication, $user);
        $this->allow($publication, [PublicationStatus::Draft]);
        $this->accountOf($publication, false);

        $this->claim($publication, PortalAction::DELETE_DRAFT, $user, ['error' => null]);
    }

    /**
     * «На портале его нет — снять»: исход публикации неизвестен, человек проверил кабинет портала и объявления
     * там не нашёл. Строка — removed, место свободно. Синхронно, портал не трогаем — поэтому без accountOf():
     * стёртая или сменённая учётка не должна запирать строку в unknown навсегда.
     *
     * @throws CrmForbidden
     * @throws PortalRejected
     */
    public function dismissUnknown(PortalPublication $publication, User $user): void
    {
        $this->authorizeRow($publication, $user);
        $this->allow($publication, [PublicationStatus::Unknown]);

        $this->whileIdle($publication, function () use ($publication, $user): void {
            $this->allow($publication, [PublicationStatus::Unknown]); // заново, под блокировкой
            $publication->forceFill(['status' => PublicationStatus::Removed, 'error' => null])->save();
            $this->journal(Journal::PORTAL_REMOVED, $publication, ['manual' => true, 'external_id' => $publication->external_id], $user);
        });
    }

    /**
     * «Принять с портала»: выбранные скалярные поля из portal_state в нашу копию. Фото, адрес и контакт
     * не меняются (PortalDiff::accept). Синхронно, портал не трогаем.
     *
     * @param  list<string>  $fields
     *
     * @throws CrmForbidden
     * @throws PortalRejected данных с портала ещё нет или идёт задание
     * @throws InvalidArgumentException поле нельзя принять (в том числе photoCount)
     */
    public function acceptPortal(PortalPublication $publication, User $user, array $fields): void
    {
        $this->authorizeRow($publication, $user);
        $this->allow($publication, [PublicationStatus::Draft, PublicationStatus::Published, PublicationStatus::Unknown]);

        // Запрос к Real Estate — до блокировки строки.
        $phones = in_array('description', $fields, true) ? $this->ownerPhones($publication->pin) : [];

        $this->whileIdle($publication, function () use ($publication, $user, $fields, $phones): void {
            // Статус и portal_state — заново, под блокировкой (whileIdle обновил модель): форма могла быть старой.
            $this->allow($publication, [PublicationStatus::Draft, PublicationStatus::Published, PublicationStatus::Unknown]);
            if ($publication->portal_state === null) {
                throw new PortalRejected(__('gshome.portals.action.not_pulled'));
            }
            $portal = PortalListing::fromArray($publication->portal_state);
            $ours = PortalDiff::accept(ListingDraft::fromArray($publication->payload), $portal, $fields);
            if (in_array('description', $fields, true)) {
                // Описание с портала может содержать чужой номер (скрапер, правка в кабинете): вырезаем, как при сборке.
                $ours = ListingDraft::fromArray([...$ours->toArray(), 'description' => PhoneScrubber::scrub($ours->description, $phones)]);
            }

            $publication->forceFill([
                'payload' => Secrets::scrub($ours->toArray()),
                'diff' => PortalDiff::between($ours, $portal),
                'ours_changed_at' => now(),
            ])->save();
            $this->journal(Journal::PORTAL_ACCEPTED, $publication, ['fields' => array_values($fields)], $user);
        });
    }

    /**
     * «Изменить»: только наша копия, без портала. Контакт строки сохраняется. Если с портала уже читали —
     * diff пересчитывается: непустой у опубликованного и есть пометка «наше изменено, не отправлено».
     *
     * @throws CrmForbidden
     * @throws PortalRejected
     */
    public function editOurs(PortalPublication $publication, User $user, ListingDraft $draft): void
    {
        $this->authorizeRow($publication, $user);
        $this->allow($publication, [PublicationStatus::Draft, PublicationStatus::Published]);

        $this->whileIdle($publication, function () use ($publication, $user, $draft): void {
            $payload = $this->payloadFor($publication, $draft);
            $attributes = ['payload' => $payload, 'ours_changed_at' => now()];
            if ($publication->portal_state !== null) {
                $attributes['diff'] = PortalDiff::between(ListingDraft::fromArray($payload), PortalListing::fromArray($publication->portal_state));
            }

            $publication->forceFill($attributes)->save();
            $this->journal(Journal::PORTAL_EDITED, $publication, [], $user);
        });
    }

    /**
     * Учётка, от которой идут действия над строкой: та, с которой строка создана (portal_account_id).
     * Стёрта — отказ с текстом, а не InvalidArgumentException из PortalClients::for (Review Focus 5).
     *
     * @param  bool  $needsPhone  действие отправляет объявление (черновик, публикация, правка): номер должен быть подтверждён
     *
     * @throws PortalRejected
     */
    public function accountOf(PortalPublication $publication, bool $needsPhone): PortalAccount
    {
        $label = $this->label($publication->portal);
        $account = $publication->account;
        if ($account === null || $account->trashed()) {
            $owner = $account !== null ? $account->user : $publication->user;

            throw new PortalRejected(__('gshome.portals.action.account_gone', ['name' => $owner->name ?? '', 'portal' => $label]));
        }
        // Логин сменили после создания строки: объявление осталось в прежнем кабинете, действовать по нему
        // с новой учётки нельзя. Смена только пароля — тот же кабинет. null — старая строка, не блокируем.
        if ($publication->account_login !== null && ! self::sameLogin($publication->account_login, (string) $account->login)) {
            throw new PortalRejected(__('gshome.portals.action.account_changed', ['name' => $account->user->name ?? '', 'portal' => $label]));
        }
        if ($account->status === PortalAccountStatus::AuthFailed || ($needsPhone && $account->status === PortalAccountStatus::PhoneNotApproved)) {
            $key = $account->status === PortalAccountStatus::PhoneNotApproved ? 'phone_not_approved' : 'auth_failed';

            throw new PortalRejected(__("gshome.portals.start.{$key}", ['portal' => $label]));
        }

        return $account;
    }

    /**
     * Строка создана под тем же логином, что у учётки сейчас. Только тогда 404 портала значит «снято»:
     * после смены логина 404 даёт и живое объявление прежнего кабинета. null (старая строка) — не известно.
     */
    public function loginMatches(PortalPublication $publication): bool
    {
        $account = $publication->account;

        return $publication->account_login !== null && $account !== null && ! $account->trashed()
            && self::sameLogin($publication->account_login, (string) $account->login);
    }

    /** Логины — почта или телефон: сравниваем без регистра и пробелов по краям. */
    private static function sameLogin(string $a, string $b): bool
    {
        return mb_strtolower(trim($a)) === mb_strtolower(trim($b));
    }

    // --- Итог задания PortalAction ---

    /** Черновик на портале сохранён: строка — «черновик». */
    public function draftSaved(PortalPublication $publication, string $draftId, ?User $by): void
    {
        $this->activate($publication, [
            'status' => PublicationStatus::Draft, 'draft_id' => $draftId, 'error' => null, 'ours_changed_at' => null,
            // Старая строка без логина получает логин учётки, с которой задание начинало (связь загружена в accountOf).
            'account_login' => $publication->account_login ?? $publication->account?->login,
        ]);

        $this->journal(Journal::PORTAL_DRAFT_SAVED, $publication, ['draft_id' => $draftId], $by);
    }

    /**
     * Прочитано с портала: состояние, время, расхождения; номер и ссылка — если своих ещё нет.
     * Снято на портале — наша строка removed (место свободно). Модерация — только в portal_state, статус наш.
     * Исход публикации был неизвестен (unknown), а объявление на портале живо — значит, опубликовано: published.
     * Неизвестный исход на ss.ge, а заявка — черновик: строка снова draft.
     */
    public function pulled(PortalPublication $publication, PortalListing $listing, ?User $by, bool $journal = true): void
    {
        $diff = PortalDiff::between(ListingDraft::fromArray($publication->payload), $listing);
        $attributes = [
            'portal_state' => Secrets::scrub($listing->toArray()),
            'synced_at' => now(),
            'diff' => $diff,
            'external_number' => $publication->external_number ?? $listing->number,
            'external_url' => $publication->external_url ?? $listing->url,
        ];

        $found = $publication->status === PublicationStatus::Unknown && in_array($listing->status, ['active', 'moderation', 'unpaid'], true);
        // ss.ge: create-application не прошёл — заявка всё ещё черновик (id черновика = id заявки). Строка снова
        // «черновик»: его можно опубликовать или удалить, слот ss.ge не висит на unknown.
        $stillDraft = $publication->status === PublicationStatus::Unknown && $publication->portal === Portal::SsGe
            && $listing->status === 'draft' && $publication->draft_id !== null;
        if ($stillDraft) {
            $attributes = ['status' => PublicationStatus::Draft, 'external_id' => null, 'external_number' => null, 'external_url' => null, 'error' => null] + $attributes;
        }
        if ($found) {
            $attributes = [
                'status' => PublicationStatus::Published,
                'external_number' => $listing->number ?? $publication->external_number,
                'external_url' => $listing->url ?? $publication->external_url,
                'draft_id' => null, // ss.ge: черновик стал объявлением с тем же applicationId
                'error' => null,
                'published_at' => now(),
                // Не оплачено — объявление не публично, срок 30 дней не идёт.
                'expires_at' => $publication->portal === Portal::MyHome && $listing->status !== 'unpaid' ? now()->addDays(self::MYHOME_TTL_DAYS) : null,
            ] + $attributes;
        }
        if ($publication->status === PublicationStatus::Published && $listing->status === 'unpaid') {
            $attributes['expires_at'] = null; // markPublished поставил срок до чтения статуса; не оплачено — срока нет
        }
        $this->activate($publication, $attributes);

        if ($found) {
            $this->journal(Journal::PORTAL_PUBLISHED, $publication, ['external_id' => $publication->external_id, 'found_by_pull' => true], $by);
        }
        if ($journal) {
            $this->journal(Journal::PORTAL_PULLED, $publication, ['portal_status' => $listing->status, 'diff' => array_keys($diff)], $by);
        }
        if ($listing->status === 'removed' && $publication->status !== PublicationStatus::Removed) {
            $this->markRemoved($publication, $by);
        }
    }

    /** Наша копия ушла на портал: прежнее прочитанное устарело (задание тут же перечитает, если сможет). */
    public function pushed(PortalPublication $publication, ?User $by): void
    {
        $publication->forceFill(['error' => null, 'portal_state' => null, 'synced_at' => null, 'diff' => null, 'ours_changed_at' => null])->save();

        $this->journal(Journal::PORTAL_PUSHED, $publication, [], $by);
    }

    public function draftDeleted(PortalPublication $publication, ?User $by): void
    {
        $draftId = $publication->draft_id;
        $publication->forceFill(['status' => PublicationStatus::Removed, 'draft_id' => null, 'error' => null])->save();

        $this->journal(Journal::PORTAL_DRAFT_DELETED, $publication, ['draft_id' => $draftId], $by);
    }

    /**
     * Действие не удалось. Строка, у которой на портале уже есть черновик или объявление, статус сохраняет
     * (ошибка — в error); queued (на портале ещё ничего) — failed. Исход публикации неизвестен — unknown.
     */
    public function actionFailed(PortalPublication $publication, string $action, Throwable|string $error, ?User $by): void
    {
        if ($error instanceof PortalOutcomeUnknown && $action === PortalAction::PUBLISH) {
            $this->markFailed($publication, $error, $by);

            return;
        }

        $message = $error instanceof Throwable ? $error->getMessage() : $error;
        $status = $publication->status === PublicationStatus::Queued ? PublicationStatus::Failed : $publication->status;
        $publication->forceFill(['status' => $status, 'error' => $message])->save();

        $event = $action === PortalAction::PUBLISH ? Journal::PORTAL_PUBLISH_FAILED : Journal::PORTAL_ACTION_FAILED;
        $this->journal($event, $publication, ['action' => $action, 'error' => $message], $by);
    }

    /** Задание закончилось (успех, ошибка или падение): строка снова свободна для действий. */
    public function finish(PortalPublication $publication): void
    {
        $publication->forceFill(['action' => null])->save();
    }

    /**
     * Действие над существующей строкой: вести объект (canManage) и вправе пользоваться учёткой строки.
     *
     * @throws CrmForbidden
     * @throws PortalRejected
     */
    private function authorizeRow(PortalPublication $publication, User $user): void
    {
        $this->authorize($publication->pin, $user);
        $this->authorizeAccountUse($publication, $user);
    }

    /**
     * Учёткой строки пользуется её хозяин или тот, кто вправе действовать за него (тимлид за своего агента).
     * Иначе после передачи пина новый держатель действовал бы с учётки прежнего агента.
     *
     * @throws PortalRejected
     */
    public function authorizeAccountUse(PortalPublication $publication, User $user): void
    {
        $owner = $publication->account !== null ? $publication->account->user : $publication->user;
        if ($owner === null || $owner->is($user) || OrgAccess::canActFor($user, $owner)) {
            return;
        }

        throw new PortalRejected(__('gshome.portals.action.not_your_account', ['name' => $owner->name, 'portal' => $this->label($publication->portal)]));
    }

    /** @throws CrmForbidden */
    private function authorize(?ListingPin $pin, User $user): void
    {
        if ($pin === null || ! $pin->isActive() || ! $this->pins->canManage($pin, $user)) {
            throw new CrmForbidden('Cannot manage portal publications of this pin.');
        }
    }

    /**
     * @param  list<PublicationStatus>  $statuses
     *
     * @throws PortalRejected
     */
    private function allow(PortalPublication $publication, array $statuses): void
    {
        if (! in_array($publication->status, $statuses, true)) {
            throw new PortalRejected(__('gshome.portals.action.not_allowed'));
        }
    }

    /**
     * Захват строки под задание: action ставится одним UPDATE … WHERE action IS NULL — двойное нажатие
     * (два запроса со «старой» моделью) упирается в базу. Задание ставится после фиксации.
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws PortalRejected уже выполняется
     * @throws AlreadyPublished вход в живой статус упёрся в индекс portal_publications_active
     */
    private function claim(PortalPublication $publication, string $action, User $by, array $attributes = []): void
    {
        // Снимок из базы, а не из модели: у только что созданной модели нет колонок, которые она не задавала.
        $before = (array) DB::table($publication->getTable())->where('id', $publication->id)->first();
        try {
            DB::transaction(function () use ($publication, $action, $attributes): void {
                $claimed = PortalPublication::query()->whereKey($publication->id)->whereNull('action')
                    ->update(['action' => $action, 'updated_at' => now()]);
                if ($claimed !== 1) {
                    throw new PortalRejected(__('gshome.portals.action.busy'));
                }
                $publication->forceFill($attributes + ['action' => $action])->save();
            });
        } catch (UniqueConstraintViolationException $e) {
            $publication->discardChanges();

            throw new AlreadyPublished("Already published or queued on {$publication->portal->value}.", 0, $e);
        } catch (PortalRejected $e) {
            $publication->discardChanges();

            throw $e;
        }

        $this->dispatch($publication, $action, $by, $before);
    }

    /**
     * Не удалось поставить задание (Redis лёг): строка возвращается как была до захвата — иначе она навсегда
     * «выполняется», а переиспользованная потеряла бы прежние данные и осталась бы queued. Новая строка удаляется.
     *
     * @param  ?array<string, mixed>  $before  сырые значения строки до захвата; null — строка создана этим нажатием
     */
    private function dispatch(PortalPublication $publication, string $action, User $by, ?array $before): void
    {
        try {
            dispatch((new PortalAction($publication->id, $action, $by->id))->afterCommit());
        } catch (Throwable $e) {
            if ($before === null) {
                $publication->forceDelete();
            } else {
                PortalPublication::query()->whereKey($publication->id)->update(Arr::except($before, ['id']));
                $publication->setRawAttributes($before, true);
            }

            throw $e;
        }
    }

    /**
     * Синхронная правка нашей копии: под блокировкой строки и только когда задания нет — иначе задание
     * отправило бы на портал одно, а в карточке осталось бы другое.
     *
     * @param  callable(): void  $change
     *
     * @throws PortalRejected
     */
    private function whileIdle(PortalPublication $publication, callable $change): void
    {
        DB::transaction(function () use ($publication, $change): void {
            $locked = PortalPublication::query()->whereKey($publication->id)->lockForUpdate()->firstOrFail();
            if ($locked->action !== null) {
                throw new PortalRejected(__('gshome.portals.action.busy'));
            }
            $publication->setRawAttributes($locked->getAttributes(), true);
            $change();
        });
    }

    /**
     * Наша копия с контактом строки: черновик и публикация идут с учётки строки и её номером.
     *
     * @return array<string, mixed>
     */
    private function payloadFor(PortalPublication $publication, ListingDraft $draft): array
    {
        return Secrets::scrub(['contactName' => $publication->contact_name, 'contactPhone' => $publication->contact_phone] + $draft->toArray());
    }

    /**
     * Номера собственника объекта; Real Estate недоступен — пусто (PhoneScrubber всё равно режет любые мобильные и +995).
     *
     * @return list<string>
     */
    private function ownerPhones(ListingPin $pin): array
    {
        try {
            $listing = app(RealEstateClient::class)->listing($pin->listing_id);
        } catch (RealEstateException) {
            return [];
        }

        return $listing === null ? [] : DraftBuilder::ownerPhones($listing);
    }

    /** @return Builder<PortalPublication> */
    private function rowsOf(ListingPin $pin, Portal $portal): Builder
    {
        return PortalPublication::query()->where('listing_pin_id', $pin->id)->where('portal', $portal->value);
    }

    private function label(Portal $portal): string
    {
        return $portal === Portal::SsGe ? 'ss.ge' : 'MyHome';
    }

    /** @throws PortalRejected */
    private function accountFor(User $user, Portal $portal): PortalAccount
    {
        $label = $this->label($portal);
        $account = $this->accounts->current($user, $portal);
        if ($account === null) {
            throw new PortalRejected(__('gshome.portals.start.no_account', ['portal' => $label]));
        }
        if ($account->status->blocksPublishing()) {
            $key = $account->status === PortalAccountStatus::PhoneNotApproved ? 'phone_not_approved' : 'auth_failed';

            throw new PortalRejected(__("gshome.portals.start.{$key}", ['portal' => $label]));
        }

        return $account;
    }

    /**
     * Повтор переиспользует ту же запись: из queued (первая попытка) и из failed (повтор).
     * Из unknown, publishing и published — нет: объявление уже есть или могло появиться.
     *
     * @throws AlreadyPublished запись в живом статусе или, пока она была failed, на портал поставили другую
     */
    public function markPublishing(PortalPublication $publication): void
    {
        if (! in_array($publication->status, [PublicationStatus::Queued, PublicationStatus::Failed], true)) {
            throw new AlreadyPublished("Cannot publish again from status {$publication->status->value}.");
        }

        $this->activate($publication, ['status' => PublicationStatus::Publishing, 'error' => null]);
    }

    public function markPublished(PortalPublication $publication, PublishedRef $ref, ?User $by = null): void
    {
        $this->activate($publication, [
            'status' => PublicationStatus::Published,
            'external_id' => $ref->externalId,
            'external_url' => $ref->url,
            'external_number' => $ref->number,
            'ours_changed_at' => null,
            'draft_id' => null, // черновик стал объявлением (MyHome удаляет его сам после create)
            'response' => Secrets::scrub($ref->response),
            'account_login' => $publication->account_login ?? $publication->account?->login,
            'error' => null,
            'published_at' => now(),
            'expires_at' => $publication->portal === Portal::MyHome ? now()->addDays(self::MYHOME_TTL_DAYS) : null,
        ]);

        $this->journal(Journal::PORTAL_PUBLISHED, $publication, ['external_id' => $ref->externalId], $by);
    }

    /**
     * Ошибка — failed (можно повторить). Исход неизвестен (PortalOutcomeUnknown) — статус unknown, он держит место:
     * автоповтора нет, id объявления (если известен) сохраняем, человек проверит портал.
     */
    public function markFailed(PortalPublication $publication, Throwable|string $error, ?User $by = null): void
    {
        $message = $error instanceof Throwable ? $error->getMessage() : $error;

        if ($error instanceof PortalOutcomeUnknown) {
            $attributes = ['status' => PublicationStatus::Unknown];
            if ($error->externalId !== null) {
                $attributes['external_id'] = $error->externalId;
            }
            $message = $error->externalId === null
                ? "Outcome unknown, check the portal: {$message}"
                : "Outcome unknown, check the portal (application {$error->externalId}): {$message}";
        } else {
            $attributes = ['status' => PublicationStatus::Failed];
        }

        $this->activate($publication, $attributes + ['error' => $message]);

        $this->journal(Journal::PORTAL_PUBLISH_FAILED, $publication, ['error' => $message], $by);
    }

    public function markRemoved(PortalPublication $publication, ?User $by = null): void
    {
        $publication->forceFill(['status' => PublicationStatus::Removed])->save();

        $this->journal(Journal::PORTAL_REMOVED, $publication, [], $by);
    }

    /**
     * Сохранить смену статуса. Вход в живой статус может упереться в индекс portal_publications_active:
     * на этот портал уже поставили другую запись. Тогда — AlreadyPublished, модель возвращается к прежним значениям.
     * Своя транзакция (точка сохранения): ошибка индекса в Postgres иначе ломает внешнюю транзакцию.
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws AlreadyPublished
     */
    private function activate(PortalPublication $publication, array $attributes): void
    {
        try {
            DB::transaction(fn () => $publication->forceFill($attributes)->save());
        } catch (UniqueConstraintViolationException $e) {
            $publication->discardChanges();

            throw new AlreadyPublished("Already published or queued on {$publication->portal->value}.", 0, $e);
        }
    }

    /** @return list<string> */
    private function activeStatuses(): array
    {
        return array_values(array_map(
            fn (PublicationStatus $s): string => $s->value,
            array_filter(PublicationStatus::cases(), fn (PublicationStatus $s): bool => $s->isActive()),
        ));
    }

    /**
     * @param  array<string, mixed>  $properties
     * @param  ?User  $by  кто нажал; null — автор строки (старый путь start/markPublishing)
     */
    private function journal(string $event, PortalPublication $publication, array $properties = [], ?User $by = null): void
    {
        Journal::record($event, $publication, [
            'portal' => $publication->portal->value,
            'listing_pin_id' => $publication->listing_pin_id,
        ] + $properties, $by ?? $publication->user);
    }
}
