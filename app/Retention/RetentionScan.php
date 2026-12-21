<?php

namespace App\Retention;

use App\Models\Client;
use App\Models\ListingObject;
use App\Models\ListingPin;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** Записи, чей срок выходит к указанному времени. Только читает. */
final class RetentionScan
{
    public function __construct(private readonly RetentionPolicy $policy) {}

    /** @return Collection<int, ListingPin> */
    public function pins(CarbonImmutable $by, ?CarbonImmutable $notBefore): Collection
    {
        // Месяц не короче 28 дней: свежее этого проверять незачем.
        return ListingPin::query()->where('status', ListingPin::ACTIVE)
            ->whereRaw('coalesce(retention_touched_at, last_activity_at, created_at) <= ?', [$by->subDays(28)->toIso8601String()])
            ->whereHas('object', fn ($q) => $q->where('status', ListingObject::OPEN))
            ->with('object', 'holder')->orderBy('id')->get()
            ->filter(fn (ListingPin $pin): bool => $this->isDue($pin, $by, $notBefore))->values();
    }

    /** @return Collection<int, Client> */
    public function clients(CarbonImmutable $by, ?CarbonImmutable $notBefore): Collection
    {
        return Client::query()
            ->whereRaw('coalesce(retention_touched_at, updated_at) <= ?', [$by->subDays((int) config('retention.tenant_days'))->toIso8601String()])
            ->orderBy('id')->get()
            ->filter(fn (Client $client): bool => $this->isDue($client, $by, $notBefore))->values();
    }

    /** @return Collection<int, ListingPin|Client> у кого срок вышел раньше — первые */
    public function due(CarbonImmutable $by, ?CarbonImmutable $notBefore): Collection
    {
        /** @var Collection<int, ListingPin|Client> $all */
        $all = collect([...$this->pins($by, $notBefore)->all(), ...$this->clients($by, $notBefore)->all()]);

        return $all->sortBy(fn (ListingPin|Client $record): int => (int) $this->policy->dueAt($record, $notBefore)?->getTimestamp())->values();
    }

    private function isDue(ListingPin|Client $record, CarbonImmutable $by, ?CarbonImmutable $notBefore): bool
    {
        $due = $this->policy->dueAt($record, $notBefore);

        return $due !== null && $due->lessThanOrEqualTo($by);
    }
}
