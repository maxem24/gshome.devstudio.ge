<?php

namespace App\Jobs;

use App\Models\ListingObject;
use App\RealEstate\Exceptions\RealEstateException;
use App\RealEstate\Exceptions\RealEstateRefreshNotFound;
use App\RealEstate\Listing;
use App\RealEstate\ListingRefresh;
use App\RealEstate\RealEstateClient;
use App\Retention\SiteState;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Проверка объекта на сайтах перед вопросом о сроке хранения. Итог пишется на объект; людям ничего не шлём
 * (этим отличается от PollListingRefresh). Нет ответа — отмечаем только попытку: прежний итог не трогаем.
 */
class CheckRetentionSite implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    private const CAP_SECONDS = 900;

    public function __construct(
        public readonly int $objectId,
        public readonly ?string $refreshId = null,
        public readonly int $startedAt = 0,
    ) {}

    public function handle(RealEstateClient $client): void
    {
        $object = ListingObject::query()->find($this->objectId);
        if ($object === null || ! $object->isOpen()) {
            return;
        }
        if ($this->refreshId === null) {
            $object->forceFill(['site_attempted_at' => now()])->save();
        }

        $state = null;
        try {
            $state = $this->refreshId === null
                ? $client->startRefresh($object->listing_id)
                : $client->refreshState($this->refreshId);
            if ($state === null) {
                return; // 404: снято или не существует — отсюда не различить
            }
        } catch (RealEstateRefreshNotFound) {
            return;
        } catch (RealEstateException|ConnectionException $e) {
            Log::warning('Сроки хранения: проверка на сайтах не удалась', ['object' => $this->objectId, 'error' => $e->getMessage()]);
            if ($this->refreshId === null) {
                return; // не поставилась — попробуем в следующий срок
            }
        }

        if ($state?->finished()) {
            $this->save($client, $object, $state);

            return;
        }

        $started = $this->startedAt ?: now()->getTimestamp();
        if (now()->getTimestamp() - $started < self::CAP_SECONDS) {
            self::dispatch($this->objectId, $state->id ?? $this->refreshId, $started)->delay(15);
        }
    }

    private function save(RealEstateClient $client, ListingObject $object, ListingRefresh $refresh): void
    {
        $client->forgetCard($object->listing_id);
        $state = SiteState::fromRefresh($refresh);
        if ($state === SiteState::Unknown) {
            return;
        }
        $attributes = ['site_state' => $state, 'site_checked_at' => now()];
        $updated = $state === SiteState::Active ? $this->updatedAt($refresh) : null;
        if ($updated !== null && ($object->site_updated_at === null || $updated->greaterThan($object->site_updated_at))) {
            $attributes['site_updated_at'] = $updated;
        }
        $object->forceFill($attributes)->save();
    }

    private function updatedAt(ListingRefresh $refresh): ?Carbon
    {
        try {
            return $refresh->listing === null ? null : Listing::fromApi($refresh->listing, app()->getLocale())->sortAt;
        } catch (\UnexpectedValueException) {
            return null;
        }
    }
}
