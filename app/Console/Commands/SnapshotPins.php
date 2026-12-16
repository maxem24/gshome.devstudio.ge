<?php

namespace App\Console\Commands;

use App\Crm\ListingObjects;
use App\Enums\Direction;
use App\Models\ListingObject;
use App\Models\ListingPin;
use App\RealEstate\Exceptions\RealEstateException;
use App\RealEstate\Exceptions\RealEstateRateLimited;
use App\RealEstate\RealEstateClient;
use Illuminate\Console\Command;

/** Обновляет снимок объявления у открытых объектов аренды: по нему считается подбор пар. */
class SnapshotPins extends Command
{
    protected $signature = 'pins:snapshot
        {--stale= : только снимки старше этого числа часов}
        {--register : все открытые объекты без данных реестра (номер, адрес, телефон), любого направления; затем цена собственника у участий}';

    protected $description = 'Обновить цену, комнаты и микрорайон открытых объектов аренды';

    public function handle(ListingObjects $objects, RealEstateClient $client): int
    {
        $register = (bool) $this->option('register');
        $query = ListingObject::query()->where('status', ListingObject::OPEN);
        // Реестр (15.12.2026): объектам, взятым до него, не хватает снимка исходного объявления.
        $register ? $query->whereNull('external_id') : $query->where('direction', Direction::Rent);
        $stale = $this->option('stale');
        if (is_numeric($stale)) {
            $query->where(fn ($q) => $q->whereNull('snapshot_at')->orWhere('snapshot_at', '<', now()->subHours((int) $stale)));
        }

        $updated = 0;
        // По id: объекты, склеенные по ходу, закроются, и их уже не отдадут повторно.
        foreach ($query->orderBy('id')->cursor() as $object) {
            // Склейка могла закрыть объект раньше, чем до него дошла очередь.
            if (! $object->fresh()?->isOpen()) {
                continue;
            }
            try {
                $listing = $client->listing($object->listing_id);
            } catch (RealEstateRateLimited $e) {
                // Квота кончилась: остальные дождутся следующего запуска, а не получат по 429.
                $this->warn("Лимит API, остановлено на {$object->listing_id}");
                break;
            } catch (RealEstateException $e) {
                $listing = null;
                $this->warn("{$object->listing_id}: {$e->getMessage()}");
            }
            if ($listing === null) {
                $this->warn("Объявление {$object->listing_id} недоступно, пропущено");
            } else {
                // Свежее объявление знает свою группу дублей: findOpen склеивает объекты.
                $target = $objects->findOpen($listing->id, $listing->clusterId, $objects->copyIds($listing));
                // Объект закрыли, пока шли за объявлением: пропускаем (пауза квоты ниже сохраняется).
                // Снимок — только у объекта этого же объявления: у объекта другой копии цена и район могут быть иными.
                if ($target !== null && $target->listing_id === $listing->id && $objects->snapshot($target, $listing, touch: true)) {
                    $updated++;
                }
            }
            // Квота API: не больше трёх запросов в секунду.
            if (! app()->runningUnitTests()) {
                usleep(300_000);
            }
        }
        $this->info("Обновлено снимков: {$updated}");
        if ($register) {
            $this->info('Цена собственника заполнена у участий: '.$this->fillOwnerPrices());
        }

        return self::SUCCESS;
    }

    /** Участиям, взятым до реестра, — цена собственника из снимка объекта (доллары, иначе лари). */
    private function fillOwnerPrices(): int
    {
        $filled = 0;
        ListingPin::query()
            ->where('status', ListingPin::ACTIVE)
            ->whereNull('owner_price')
            ->with('object')
            ->chunkById(200, function ($pins) use (&$filled): void {
                foreach ($pins as $pin) {
                    $object = $pin->object;
                    [$price, $currency] = match (true) {
                        $object?->price_usd !== null && (float) $object->price_usd > 0 => [$object->price_usd, 'USD'],
                        $object?->price_gel !== null && (float) $object->price_gel > 0 => [$object->price_gel, 'GEL'],
                        default => [null, null],
                    };
                    if ($price !== null) {
                        $pin->update(['owner_price' => $price, 'owner_currency' => $currency]);
                        $filled++;
                    }
                }
            });

        return $filled;
    }
}
