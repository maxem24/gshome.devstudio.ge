<?php

namespace App\Jobs;

use App\Models\PortalPublication;
use App\Models\User;
use App\Notifications\PortalActionDone;
use App\Portals\Exceptions\PortalAuthFailed;
use App\Portals\Exceptions\PortalException;
use App\Portals\Exceptions\PortalNotFound;
use App\Portals\Exceptions\PortalOutcomeUnknown;
use App\Portals\Exceptions\PortalRejected;
use App\Portals\ListingDraft;
use App\Portals\PaysListings;
use App\Portals\Portal;
use App\Portals\PortalAccounts;
use App\Portals\PortalClient;
use App\Portals\PortalClients;
use App\Portals\PortalError;
use App\Portals\PortalListing;
use App\Portals\Publications;
use App\Portals\PublicationStatus;
use App\RealEstate\Exceptions\RealEstateException;
use Closure;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Одно действие карточки «Порталы» над публикацией: черновик, публикация, чтение, отправка, удаление черновика.
 * Ставит Publications после захвата строки (action); здесь — сеть и итог, в конце action снимается всегда.
 *
 * Задания одного аккаунта идут строго по одному (WithoutOverlapping по portal_account_id): у ss.ge один слот
 * черновика на аккаунт. Ждущее задание возвращается в очередь — поэтому не tries = 1 (повтор после release
 * был бы второй попыткой и падал бы до handle), а retryUntil + maxExceptions = 1 + failOnTimeout: ждать можно,
 * повторять после ошибки или таймаута — нет. От повторного запуска после смерти воркера — отметка «начато».
 */
class PortalAction implements ShouldQueue
{
    use Queueable;

    public const SAVE_DRAFT = 'save_draft';

    public const PUBLISH = 'publish';

    /**
     * Не задание PortalAction, а занятость строки: перед публикацией собирается полная информация с сайта
     * (PublishAfterRefresh). Когда сбор закончен, строка под тем же замком переходит в PUBLISH.
     */
    public const COLLECT = 'collect';

    public const PULL = 'pull';

    public const PUSH = 'push';

    public const DELETE_DRAFT = 'delete_draft';

    /** MyHome: оплатить с баланса объявление, которое портал держит «не оплаченным». */
    public const PAY = 'pay';

    /** Действия, которые отправляют объявление на портал: номер агента должен быть подтверждён. */
    private const SENDS_LISTING = [self::SAVE_DRAFT, self::PUBLISH, self::PUSH];

    /**
     * ss.ge идёт руками сборщика агента: очередь на сайте до 2 мин, вход, до 20 фото по 10 мин на худший случай —
     * берём 20 мин. Порядок: timeout (1200) < LOCK_SECONDS (1220) < timeout supervisor (1260) < retry_after (1320).
     */
    public int $timeout = 1200;

    /** Первое же исключение — failed(), без повтора: портал мог уже принять запрос. */
    public int $maxExceptions = 1;

    public bool $failOnTimeout = true;

    /** Сколько ждать, пока занят аккаунт (задание другого объявления того же агента). */
    private const WAIT_MINUTES = 30;

    /** Замок аккаунта живёт дольше задания (1200 с), но снимается раньше retry_after (1320 с), если воркер умер. */
    public const LOCK_SECONDS = 1220;

    public const RELEASE_SECONDS = 10;

    public readonly int $accountId;

    /** Метка запуска: по ней повторный запуск того же задания узнаёт, что первый уже ходил на портал. */
    public readonly string $runId;

    public function __construct(public readonly int $publicationId, public readonly string $action, public readonly int $userId)
    {
        $this->accountId = (int) PortalPublication::query()->whereKey($publicationId)->value('portal_account_id');
        $this->runId = (string) Str::uuid();
        $this->onConnection(config()->string('queue.portals_connection', 'redis-portals'));
        $this->onQueue('portals');
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('portal-account:'.$this->accountId))
                ->releaseAfter(self::RELEASE_SECONDS)
                ->expireAfter(self::LOCK_SECONDS),
        ];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(self::WAIT_MINUTES);
    }

    public function startedKey(): string
    {
        return 'portal-action:started:'.$this->runId;
    }

    /**
     * Отметка «неидемпотентный запрос ушёл»: ставится клиентом прямо перед statements/create (MyHome) или
     * create-application (ss.ge). Только с ней прерванная публикация — «исход неизвестен»; без неё на портале
     * ничего не публиковалось (умерли на черновике или фото), и строка остаётся черновиком или становится failed.
     */
    public function createSentKey(): string
    {
        return 'portal-action:create-sent:'.$this->runId;
    }

    public function handle(Publications $publications, PortalAccounts $accounts): void
    {
        $row = PortalPublication::query()->find($this->publicationId);
        if ($row === null || $row->action !== $this->action) {
            return; // строку удалили или действие уже закрыто (failed() после падения)
        }
        $by = User::query()->find($this->userId);

        if (! Cache::add($this->startedKey(), true, now()->addHour())) {
            // Тот же запуск уже был: воркер умер посреди запроса. На портал второй раз не идём.
            $publications->actionFailed($row, $this->action, $this->interrupted($row), $by);
            $publications->finish($row);
            $this->notify($row, true, $by);

            return;
        }

        $failed = false;
        try {
            // Между захватом и запуском пин могли передать: нажавший всё ещё вправе пользоваться учёткой строки?
            if ($by === null) {
                throw PortalRejected::because('gshome.portals.action.not_allowed');
            }
            $publications->authorizeAccountUse($row, $by);
            $account = $publications->accountOf($row, in_array($this->action, self::SENDS_LISTING, true));
            $this->run($row, PortalClients::for($row->portal, $account, 'pub-'.$row->id.'-'.$this->runId), $publications, $by);
        } catch (PortalAuthFailed $e) {
            // Портал не пустил учётку строки: она «вход не удался», агенту — уведомление (нажимал, может, не он).
            $failed = true;
            $publications->actionFailed($row, $this->action, $e, $by);
            // Учётка — из строки (не из переменной try): так защита от null не зависит от того, где брошено.
            $account = $row->account;
            if ($account !== null) {
                $accounts->markAuthFailed($account);
                if ($account->user_id !== $this->userId) {
                    $account->user?->notify(new PortalActionDone($row->id, $this->action, $row->error, $row->error_code));
                }
            }
        } catch (PortalException $e) {
            // Код отказа (если известен) — в строку: текст показывается на языке смотрящего.
            $failed = true;
            $publications->actionFailed($row, $this->action, $e, $by);
        } catch (Throwable $e) {
            // Ошибка кода: строке — общий текст, подробности — в Bugsnag через failed().
            $failed = true;
            $publications->actionFailed($row, $this->action, $this->failedText($row), $by);

            throw $e;
        } finally {
            $publications->finish($row);
            $this->notify($row, $failed, $by);
        }
    }

    /**
     * Воркер убит по таймауту или упал до finally: строка не должна остаться «выполняется».
     * Если handle() успел закрыть действие — здесь ничего.
     */
    public function failed(?Throwable $e): void
    {
        $row = PortalPublication::query()->find($this->publicationId);
        if ($row === null || $row->action !== $this->action) {
            return;
        }
        $by = User::query()->find($this->userId);
        $started = Cache::has($this->startedKey());

        $publications = app(Publications::class);
        $publications->actionFailed($row, $this->action, $started ? $this->interrupted($row) : $this->failedText($row), $by);
        $publications->finish($row);
        // Убит между markPublished и концом (чтение кабинета): объявление уже на портале — строка в таблицу всё равно.
        if ($this->action === self::PUBLISH) {
            $publications->queueSheetRow($row->refresh());
        }
        $this->notify($row, true, $by); // тот же текст, что в строке: «прервалось» только если задание начиналось
    }

    /** @return Closure(?string): void id нового черновика — в строку сразу, до фото */
    private function rememberDraft(PortalPublication $row): Closure
    {
        return function (?string $id) use ($row): void {
            $row->forceFill(['draft_id' => $id])->save();
        };
    }

    /** @throws PortalException */
    private function run(PortalPublication $row, PortalClient $client, Publications $publications, ?User $by): void
    {
        $draft = ListingDraft::fromArray($row->payload);

        switch ($this->action) {
            case self::SAVE_DRAFT:
                $publications->draftSaved($row, $client->saveDraft($draft, $row->draft_id, $this->rememberDraft($row)), $by);
                break;

            case self::PUBLISH:
                // MyHome без черновика — сразу объявление, одним create (решение 21.12): черновик не нужен ни агенту,
                // ни порталу, а фото так грузятся один раз. Черновик, сохранённый агентом, публикуется и удаляется ниже.
                $publications->stage($row, PortalPublication::STAGE_PHOTOS);
                $createSent = function () use ($row, $publications): void {
                    $this->markCreateSent();
                    $publications->stage($row, PortalPublication::STAGE_CREATE);
                };
                if ($row->portal === Portal::MyHome && $row->draft_id === null) {
                    $publications->markPublished($row, $client->publish($draft, $createSent), $by);
                    $this->afterPublish($row, $client, $publications, $by);
                    break;
                }
                // ss.ge без черновика — сначала черновик, и его id сразу в строку: при сбое публикации он не теряется
                // (иначе слот ss.ge выглядел бы чужим и каждое следующее сохранение получало бы отказ).
                // Черновик есть, но не дособран (обрыв посреди фото: строка не Draft) — перезаписываем свой же.
                if ($row->draft_id === null || $row->status !== PublicationStatus::Draft) {
                    $publications->draftSaved($row, $client->saveDraft($draft, $row->draft_id, $this->rememberDraft($row)), $by);
                }
                $publications->markPublished($row, $client->publishDraft((string) $row->draft_id, $draft, $createSent), $by);
                $this->afterPublish($row, $client, $publications, $by);
                break;

            case self::PAY:
                // Сначала свежий статус: уже оплачено (агент заплатил в кабинете) — второй раз не платим.
                $publications->pulled($row, $this->fetched($row, $client, $publications), $by, journal: false);
                if ($this->unpaid($row)) {
                    if (! $client instanceof PaysListings) {
                        throw PortalRejected::because('gshome.portals.action.not_allowed');
                    }
                    $client->pay((string) $row->external_id);
                    $this->refresh($row, $client, $publications, $by);
                }
                if ($this->unpaid($row)) {
                    throw PortalRejected::because('gshome.portals.errors.myhome_not_paid', ['portal' => 'MyHome']);
                }
                break;

            case self::PULL:
                $publications->pulled($row, $this->fetched($row, $client, $publications), $by);
                break;

            case self::PUSH:
                $client->update((string) $row->external_id, $draft);
                $publications->pushed($row, $by);
                $this->refresh($row, $client, $publications, $by);
                break;

            case self::DELETE_DRAFT:
                $client->deleteDraft((string) $row->draft_id);
                $publications->draftDeleted($row, $by);
                break;

            default:
                throw new PortalException("Unknown portal action {$this->action}.");
        }
    }

    /**
     * «Подтянуть данные». 404 портала (PortalNotFound) — «снято на портале» только если логин учётки не менялся с
     * публикации: после смены логина 404 даёт и живое объявление прежней учётки, а removed освободил бы место.
     *
     * @throws PortalException
     */
    private function fetched(PortalPublication $row, PortalClient $client, Publications $publications): PortalListing
    {
        try {
            return $client->fetch((string) $row->external_id);
        } catch (PortalNotFound) {
            if (! $publications->loginMatches($row)) {
                throw PortalException::because('gshome.portals.action.not_found', ['portal' => $row->portal->label()]);
            }

            return new PortalListing('removed', [], 0, null, null);
        }
    }

    /**
     * После публикации и отправки — прочитать объявление: номер (MyHome отдаёт его только в edit/{uuid}),
     * статус модерации и состояние, с которым «Изменить» сравнит нашу копию. Сбой чтения действие не отменяет.
     */
    private function refresh(PortalPublication $row, PortalClient $client, Publications $publications, ?User $by): void
    {
        if ($row->external_id === null) {
            return;
        }

        try {
            $publications->pulled($row, $client->fetch($row->external_id), $by, journal: false);
        } catch (PortalException|RealEstateException $e) { // Real Estate недоступен — опубликованное не портим
            Log::warning("Portal publication {$row->id}: read after {$this->action} failed: ".$e->getMessage());
        }
    }

    /**
     * Перед самим запросом публикации. Не записалась отметка — запрос не отправляем: иначе обрыв после него
     * выглядел бы как «ничего не ушло», и «Опубликовать» дало бы дубль.
     *
     * @throws PortalException
     */
    /** @throws PortalException */
    private function afterPublish(PortalPublication $row, PortalClient $client, Publications $publications, ?User $by): void
    {
        try {
            $this->refresh($row, $client, $publications, $by);
            $this->payIfUnpaid($row, $client, $publications, $by);
        } finally {
            // После refresh: у MyHome номер и ссылка приходят из кабинета. Упал refresh чем угодно — объявление
            // уже на портале, строка в таблицу всё равно (failed() до сюда не дойдёт: action уже снят).
            $publications->queueSheetRow($row);
        }
    }

    /**
     * Сразу после публикации: портал держит объявление «не оплаченным» (MyHome сверх бесплатного лимита) — оплатить
     * с баланса (решение 21.12). Не вышло — публикация остаётся (объявление создано), агент видит «Не оплачено» и
     * кнопку «Оплатить»; причина — в лог. В лимите объявление сразу активно, и оплата не вызывается.
     */
    private function payIfUnpaid(PortalPublication $row, PortalClient $client, Publications $publications, ?User $by): void
    {
        if (! $client instanceof PaysListings || ! $this->unpaid($row)) {
            return;
        }
        $publications->stage($row, PortalPublication::STAGE_PAY);
        try {
            $client->pay((string) $row->external_id);
        } catch (PortalException $e) {
            Log::warning("Portal publication {$row->id}: payment after publish failed: ".$e->getMessage());

            return;
        }
        $this->refresh($row, $client, $publications, $by);
    }

    private function unpaid(PortalPublication $row): bool
    {
        return $row->status === PublicationStatus::Published && $row->external_id !== null
            && ($row->portal_state['status'] ?? null) === 'unpaid';
    }

    private function markCreateSent(): void
    {
        if (! Cache::put($this->createSentKey(), true, now()->addHour())) {
            throw new PortalException('Не удалось записать отметку отправки публикации в кеш — публикация не отправлена.');
        }
    }

    /**
     * Задание прервалось (воркер умер, таймаут). Исход неизвестен только у публикации, чей запрос create успел
     * уйти (отметка createSentKey); у ss.ge id черновика — это id объявления, по нему «Подтянуть данные» разберётся.
     * Уже опубликованная строка (умерли на чтении после публикации) остаётся опубликованной.
     */
    private function interrupted(PortalPublication $row): PortalException
    {
        $key = 'gshome.portals.action.interrupted';
        if ($this->action !== self::PUBLISH || $row->status === PublicationStatus::Published || ! Cache::has($this->createSentKey())) {
            return PortalException::because($key);
        }

        return (new PortalOutcomeUnknown(PortalError::text($key, [], 'ru'), $row->portal === Portal::SsGe ? $row->draft_id : null))->withKey($key);
    }

    private function failedText(PortalPublication $row): PortalException
    {
        return PortalException::because('gshome.portals.action.failed.'.$this->action, ['portal' => $row->portal->label()]);
    }

    /** Итог — в колокольчик: при ошибке тот же текст и код, что в строке (переводится на языке получателя). */
    private function notify(PortalPublication $row, bool $failed, ?User $by): void
    {
        $by?->notify($failed
            ? new PortalActionDone($row->id, $this->action, $row->error, $row->error_code)
            : new PortalActionDone($row->id, $this->action, null));
    }
}
