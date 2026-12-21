<?php

namespace App\Jobs;

use App\Models\PortalPublication;
use App\Models\User;
use App\Notifications\PortalActionDone;
use App\Portals\Exceptions\PortalException;
use App\Portals\Publications;
use App\RealEstate\Exceptions\RealEstateException;
use App\RealEstate\Exceptions\RealEstateRateLimited;
use App\RealEstate\Exceptions\RealEstateRefreshNotFound;
use App\RealEstate\Exceptions\RealEstateUnavailable;
use App\RealEstate\ListingRefresh;
use App\RealEstate\ListingRefreshItem;
use App\RealEstate\RealEstateClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * «Опубликовать», а в нашей копии нет полей, без которых портал не публикует: строка занята (action = collect),
 * Real Estate собирает полную информацию с сайта (та же актуализация, что кнопка «Собрать полную информацию»),
 * а это задание ждёт её конца — как PollListingRefresh, каждый шаг ставит следующий сам, потолок 900 с.
 * Конец сбора — Publications::collected(): копия пересобирается и строка под тем же замком уходит в PUBLISH
 * (PortalAction). Сбор потерян, не дождались, Real Estate отказал — замок снят с понятной ошибкой, на портал
 * ничего не ушло. Уход со страницы ничего не отменяет. Не ShouldBeUnique: по той же причине, что PollListingRefresh.
 */
class PublishAfterRefresh implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Потолок ожидания с первой постановки, секунд (у Real Estate актуализация до 10 минут). */
    public const CAP_SECONDS = 900;

    public function __construct(
        public readonly int $publicationId,
        public readonly int $userId,
        public readonly string $refreshId,
        public readonly int $listingId,
        public readonly int $startedAt,
    ) {}

    public function handle(RealEstateClient $client, Publications $publications): void
    {
        $row = $this->row();
        if ($row === null) {
            return; // строку удалили или сбор уже закрыт
        }
        $by = User::query()->find($this->userId);

        $state = null;
        try {
            $state = $client->refreshState($this->refreshId);
        } catch (RealEstateRefreshNotFound) {
            $this->fail($row, PortalException::because('gshome.portals.errors.refresh_lost'), $by);

            return;
        } catch (RealEstateUnavailable|RealEstateRateLimited|ConnectionException $e) {
            // Сбой сети или лимит — не повод бросать: пробуем снова, пока не вышел потолок.
            Log::warning('Опрос сбора перед публикацией не удался', ['refresh' => $this->refreshId, 'publication' => $row->id, 'error' => $e->getMessage()]);
        } catch (RealEstateException $e) {
            // Доступ закрыт или запрос отвергнут: повтор ничего не изменит.
            Log::warning('Сбор перед публикацией отвергнут Real Estate', ['refresh' => $this->refreshId, 'publication' => $row->id, 'error' => $e->getMessage()]);
            $this->fail($row, PortalException::because('gshome.portals.errors.refresh_failed'), $by);

            return;
        }

        if ($state?->finished()) {
            $this->complete($client, $publications, $row, $by, $state);

            return;
        }

        $expired = now()->timestamp - $this->startedAt >= self::CAP_SECONDS
            || ($state?->deadlineAt !== null && now()->greaterThan($state->deadlineAt->copy()->addSeconds(15)));
        if ($expired) {
            $this->fail($row, PortalException::because('gshome.portals.errors.refresh_timeout'), $by);

            return;
        }

        $seconds = $state === null ? 5 : min(10, max(2, (int) ceil($state->pollAfterMs / 1000)));
        try {
            self::dispatch($this->publicationId, $this->userId, $this->refreshId, $this->listingId, $this->startedAt)->delay($seconds);
        } catch (Throwable $e) {
            // Следующий шаг не поставился — строка не должна остаться «собираем…» навсегда.
            $this->fail($row, PortalException::because('gshome.portals.errors.refresh_failed'), $by);

            throw $e;
        }
    }

    /** Задание упало (ошибка кода, воркер): замок снимается, человеку — та же ошибка, что в строке. */
    public function failed(?Throwable $e): void
    {
        $row = $this->row();
        if ($row !== null) {
            $this->fail($row, PortalException::because('gshome.portals.action.failed.publish', ['portal' => $row->portal->label()]), User::query()->find($this->userId));
        }
    }

    /** Сбор закончен: карточку — заново (кеш забыт), на языке нажавшего, как её видит окно черновика. */
    private function complete(RealEstateClient $client, Publications $publications, PortalPublication $row, ?User $by, ListingRefresh $state): void
    {
        $client->forgetCard($this->listingId);
        // Снятое GET /listings/{id} отвечает 404, как и пропавшее: признак есть только в ответе актуализации.
        if (($state->listing['status'] ?? null) === 'inactive') {
            $this->fail($row, $this->removed($state), $by);

            return;
        }

        $previous = app()->getLocale();
        if ($by !== null) {
            app()->setLocale($by->locale->value);
        }
        try {
            $listing = $client->listing($this->listingId);
            if ($listing === null) {
                $this->fail($row, PortalException::because('gshome.portals.errors.listing_gone'), $by);

                return;
            }
            // Отказ после сбора (полей нет, прав нет) снимает замок сам; уведомляем, только если снял именно он.
            if (! $publications->collected($row, $listing, $by) && $row->action === null) {
                $this->notifyFailure($row, $by);
            }
        } catch (RealEstateException|ConnectionException) {
            $this->fail($row, PortalException::because('gshome.portals.errors.refresh_failed'), $by);
        } finally {
            app()->setLocale($previous);
        }
    }

    /** «Объявление снято на ss.ge (проверено …)»: сайт и время — у самой карточки, иначе у первой копии. */
    private function removed(ListingRefresh $state): PortalException
    {
        $item = array_find($state->items, fn (ListingRefreshItem $i): bool => $i->id === $this->listingId) ?? $state->items[0] ?? null;
        $source = $item->source ?? $state->listing['source'] ?? null;
        $site = $source === 'myhome_ge' ? 'myhome.ge' : 'ss.ge';
        $time = $item?->checkedAt?->copy()->timezone(config('app.timezone'))->format('d.m.Y H:i');

        return $time === null
            ? PortalException::because('gshome.portals.errors.listing_removed_no_time', ['site' => $site])
            : PortalException::because('gshome.portals.errors.listing_removed', ['site' => $site, 'time' => $time]);
    }

    private function row(): ?PortalPublication
    {
        $row = PortalPublication::query()->find($this->publicationId);

        return $row !== null && $row->action === PortalAction::COLLECT ? $row : null;
    }

    /** Отказ — только если строка всё ещё собиралась: другая копия задания могла уже передать её в публикацию. */
    private function fail(PortalPublication $row, PortalException $error, ?User $by): void
    {
        if (app(Publications::class)->collectFailed($row, $error, $by)) {
            $this->notifyFailure($row, $by);
        }
    }

    /** Отказ — в колокольчик, как у публикации: тот же текст и код, что в строке. */
    private function notifyFailure(PortalPublication $row, ?User $by): void
    {
        if ($row->action === null && $row->error !== null) {
            $by?->notify(new PortalActionDone($row->id, PortalAction::PUBLISH, $row->error, $row->error_code));
        }
    }
}
